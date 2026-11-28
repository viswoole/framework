<?php

declare(strict_types=1);

/* 职责：保存按进程实例隔离的回调计数、心跳与最早任务期限；不执行重试或业务取消。 */

namespace Viswoole\Core\Server\Worker;

use RuntimeException;
use Swoole\Server;
use Swoole\Table;
use Swoole\Timer;
use Viswoole\Core\Server\Shutdown\ShutdownRuntime;

/**
 * fork 前分配共享槽位，进程内维护当前任务期限集合
 */
final class WorkerActivity
{
  /**
   * @var Table|null 跨进程观测表，按 PID 隔离重载期间的新旧实例
   */
  private static ?Table $workers = null;
  /**
   * @var int|null 当前进程的心跳定时器
   */
  private static ?int $timer = null;
  /**
   * @var array<string,float> 当前进程正在执行的任务期限
   */
  private static array $deadlines = [];
  /**
   * @var int 当前进程的回调序号，仅用于索引内存期限
   */
  private static int $nextId = 0;
  /**
   * @var int 任务执行上限秒数，0 表示不限制
   */
  private static int $taskSeconds = 300;

  /**
   * 初始化共享工作槽位
   *
   * @param int $size 最大进程槽位数量
   * @param int $taskSeconds 任务执行期限秒数
   * @return void 表已在 fork 前创建
   * @throws RuntimeException 无法分配共享内存
   */
  public static function prepare(int $size, int $taskSeconds): void
  {
    $table = new Table($size);
    foreach (['pid', 'worker', 'tasks', 'requests', 'retiring'] as $column) {
      $table->column($column, Table::TYPE_INT);
    }
    foreach (['heartbeat', 'deadline'] as $column) { $table->column($column, Table::TYPE_FLOAT); }
    if (!$table->create()) { throw new RuntimeException('无法分配 Worker 监控共享表'); }
    self::$workers = $table;
    self::$taskSeconds = $taskSeconds;
  }

  /**
   * 清除上一服务的静态引用
   *
   * @return void 新服务不会沿用旧计数
   */
  public static function reset(): void
  {
    self::$workers = null;
    self::$timer = null;
    self::$deadlines = [];
    self::$nextId = 0;
  }

  /**
   * 登记本次启动的 Worker 实例
   *
   * @param Server $server 当前原生服务
   * @param int $workerId 当前 Worker 槽位
   * @return void 心跳已建立
   * @throws RuntimeException 共享槽位不足
   */
  public static function started(Server $server, int $workerId): void
  {
    if (self::$workers === null) { return; }
    self::$deadlines = [];
    if (!self::$workers->set((string)getmypid(), ['pid' => getmypid(), 'worker' => $workerId,
      'tasks' => 0, 'requests' => 0, 'heartbeat' => self::now(), 'deadline' => 0, 'retiring' => 0])) {
      throw new RuntimeException('Worker 监控槽位耗尽');
    }
    self::$timer = Timer::tick(250, static function (): void {
      self::$workers?->set((string)getmypid(), ['heartbeat' => self::now()]);
    });
  }

  /**
   * 登记回调与任务期限
   *
   * @param bool $isTask 是否为 Task 回调
   * @return string|null 已登记令牌，未启用共享监控时返回 null
   */
  public static function enter(bool $isTask): ?string
  {
    $key = (string)getmypid();
    if (self::$workers === null || !self::$workers->exists($key)) { return null; }
    self::$workers->incr($key, $isTask ? 'tasks' : 'requests');
    $token = $isTask ? (string)++self::$nextId : '';
    if ($isTask && self::$taskSeconds > 0) {
      self::$deadlines[$token] = self::now() + self::$taskSeconds;
      self::publishDeadline();
    }
    return $token;
  }

  /**
   * 清理本实例回调，不能递减替代进程的槽位
   *
   * @param bool $isTask 是否为 Task 回调
   * @param string $token 回调令牌
   * @return void 计数和期限已同步
   */
  public static function leave(bool $isTask, string $token): void
  {
    // Table的decr对缺失键会自动建出pid=0的负值幽灵行，监督进程可能对pid 0发信号
    // （进程组语义），必须确认行仍在才递减。
    $key = (string)getmypid();
    if (self::$workers?->exists($key)) {
      self::$workers->decr($key, $isTask ? 'tasks' : 'requests');
    }
    if (isset(self::$deadlines[$token])) {
      unset(self::$deadlines[$token]);
      self::publishDeadline();
    }
  }

  /**
   * 退出事件停止框架心跳，防止定时器拖住优雅重载
   *
   * @return void 未排空的计数仍留作强停证据
   */
  public static function exiting(): void
  {
    if (self::$timer !== null && Timer::exists(self::$timer)) { Timer::clear(self::$timer); }
    self::$timer = null;
    if (self::$workers?->exists((string)getmypid())) {
      self::$workers->set((string)getmypid(), ['retiring' => 1]);
    }
  }

  /**
   * 清理已由 Manager 确认退出的实例
   *
   * @param int $pid 已退出的进程身份
   * @return void 停机期间保留强制中断证据
   */
  public static function failed(int $pid): void
  {
    if (!ShutdownRuntime::isStopping()) {
      $row = self::$workers?->get((string)$pid);
      if (is_array($row) && ($row['tasks'] + $row['requests']) > 0) {
        error_log('[Viswoole Worker] 异常退出 PID ' . $pid . '，中断任务 ' . $row['tasks'] . '，中断请求 ' . $row['requests']);
      }
      self::$workers?->del((string)$pid);
    }
  }

  /**
   * 获取跨进程观测表
   *
   * @return Table|null 供监督进程检查与生命周期回调清理
   */
  public static function table(): ?Table { return self::$workers; }

  /**
   * 汇总当前未清理实例的在途计数
   *
   * @param bool $isTask 是否统计任务
   * @return int 尚未排空的回调数
   */
  public static function count(bool $isTask): int
  {
    $total = 0;
    foreach (self::$workers ?? [] as $row) { $total += $row[$isTask ? 'tasks' : 'requests']; }
    return $total;
  }

  /**
   * 读取单调时钟，避免系统时间调整造成误杀
   *
   * @return float 单调秒数
   */
  public static function now(): float { return hrtime(true) / 1_000_000_000; }

  /**
   * 发布最早期限，后启动任务不能延长旧任务预算
   *
   * @return void 共享期限已更新
   */
  private static function publishDeadline(): void
  {
    // 同leave()：对缺失行的set同样会建幽灵行，确认行仍在才发布期限。
    $key = (string)getmypid();
    if (self::$workers?->exists($key)) {
      self::$workers->set($key, ['deadline' => self::$deadlines === [] ? 0 : min(self::$deadlines)]);
    }
  }
}
