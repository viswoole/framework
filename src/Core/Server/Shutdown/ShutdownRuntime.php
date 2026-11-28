<?php

/* 职责：汇总跨进程停机状态与在途计数；不负责业务重试或进程调度。 */

/*
 *  +----------------------------------------------------------------------
 *  | Viswoole [基于swoole开发的高性能快速开发框架]
 *  +----------------------------------------------------------------------
 *  | Copyright (c) 2024 https://viswoole.com All rights reserved.
 *  +----------------------------------------------------------------------
 *  | Licensed ( http://www.apache.org/licenses/LICENSE-2.0 )
 *  +----------------------------------------------------------------------
 *  | Author: ZhuChongLin <8210856@qq.com>
 *  +----------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Viswoole\Core\Server\Shutdown;

use Closure;
use Swoole\Atomic;
use Swoole\Process;
use Swoole\Server;
use Throwable;
use Viswoole\Core\Exception\ServerException;
use WeakMap;
use Viswoole\Core\Server\Worker\WorkerActivity;

/**
 * 为在途回调和用户进程保存共享停机状态，汇总退出结果
 */
final class ShutdownRuntime
{
  /**
   * @var Atomic|null 已进入处理器的 Task 总数，fork 前创建供全进程共享
   */
  private static ?Atomic $activeTasks = null;
  /**
   * @var Atomic|null 已进入回调的请求数，fork 前创建供全进程共享
   */
  private static ?Atomic $activeRequests = null;
  /**
   * @var Atomic|null 是否处于停机期间（1 为是），用于暂停恢复重投和新投递
   */
  private static ?Atomic $isStopping = null;
  /**
   * @var string|null 本次运行唯一标识，命令端据此识别回执是否属于本次启动
   */
  private static ?string $runId = null;

  /**
   * @var WeakMap<Server, list<UserProcessShutdown>>|null 各原生服务已登记的用户进程槽位
   */
  private static ?WeakMap $userProcesses = null;
  /**
   * @var Atomic|null 停机开始时的用户进程数量，跨进程共享；2147483647 表示尚未确认
   */
  private static ?Atomic $expectedUserProcesses = null;

  /**
   * @return void 必须在 Swoole fork 前初始化，供 master 和 Task Worker 共享
   */
  public static function prepare(): void
  {
    WorkerActivity::reset();
    self::$activeTasks = new Atomic(0);
    self::$activeRequests = new Atomic(0);
    self::$isStopping = new Atomic(0);
    self::$runId = bin2hex(random_bytes(16));
    self::$userProcesses = new WeakMap();
    self::$expectedUserProcesses = new Atomic(2147483647);
  }

  /**
   * 注册带停机确认的用户进程
   *
   * 在服务初始化后、启动前调用。只有原生注册成功才将回执计入对应服务。
   *
   * @param Server $server 要注册进程的原生服务
   * @param Closure(Process, UserProcessShutdown): void $handler 用户进程入口
   * @param UserProcessOptions $options 原生进程构造选项
   * @return int|false 原生进程编号，注册失败时返回 false
   * @throws ServerException 停机状态尚未初始化
   */
  public static function registerUserProcess(
    Server $server,
    Closure $handler,
    UserProcessOptions $options = new UserProcessOptions()
  ): int|false {
    $registry = self::$userProcesses ?? throw new ServerException('请先初始化服务停机状态');
    $receipt = new UserProcessShutdown();
    $id = $server->addProcess(new Process(static function (Process $process) use ($handler, $receipt): void {
      $receipt->started();
      $handler($process, $receipt);
    }, $options->redirectStdio, $options->pipeType, $options->enableCoroutine));
    if ($id !== false) {
      $receipts = $registry[$server] ?? [];
      $receipts[] = $receipt;
      $registry[$server] = $receipts;
    }
    return $id;
  }

  /**
   * 包装 Task 回调并维护共享计数
   *
   * @param Closure $handler 原事件回调
   * @param array $arguments 事件参数
   * @return mixed 原始返回值
   */
  public static function runTask(Closure $handler, array $arguments): mixed
  {
    return self::runCallback(self::$activeTasks, $handler, $arguments);
  }

  /**
   * 包装请求回调并维护共享计数
   *
   * @param Closure $handler 请求回调
   * @param array $arguments 事件参数
   * @return mixed 原始返回值
   */
  public static function runRequest(Closure $handler, array $arguments): mixed
  {
    return self::runCallback(self::$activeRequests, $handler, $arguments);
  }

  /**
   * 计数包裹回调执行，异常时也必须递减
   *
   * @param Atomic|null $counter 共享计数
   * @param Closure $handler 回调
   * @param array $arguments 参数
   * @return mixed 回调结果
   */
  private static function runCallback(?Atomic $counter, Closure $handler, array $arguments): mixed
  {
    $isTask = $counter === self::$activeTasks;
    $token = WorkerActivity::enter($isTask);
    if ($token === null) { $counter?->add(); }
    try {
      return $handler(...$arguments);
    } finally {
      if ($token !== null) { WorkerActivity::leave($isTask, $token); } else { $counter?->sub(); }
    }
  }

  /**
   * 登记 Worker 新实例，隔离重载前后的计数
   *
   * @param Server $server 原生服务
   * @param int $workerId 当前槽位
   * @return void 本实例心跳已启动
   */
  public static function workerStarted(Server $server, int $workerId): void
  {
    WorkerActivity::started($server, $workerId);
  }

  /**
   * 停止 Worker 专属心跳，不中断任务续租
   *
   * @return void 退出排空不被心跳定时器阻塞
   */
  public static function workerExited(): void
  {
    WorkerActivity::exiting();
  }

  /**
   * 合并原生 Worker 与低层直接回调计数
   *
   * @param bool $isTask 是否统计任务
   * @return int 尚未完成的回调数量
   */
  private static function activeCount(bool $isTask): int
  {
    $counter = $isTask ? self::$activeTasks : self::$activeRequests;
    return ($counter?->get() ?? 0) + WorkerActivity::count($isTask);
  }

  /**
   * @return bool 停止期间暂停恢复重投和新投递
   */
  public static function isStopping(): bool
  {
    return self::$isStopping?->get() === 1;
  }

  /**
   * 落盘运行中回执
   *
   * @param Server $server 原生服务
   * @return void 记录本次实际启动配置，避免命令读取已变更配置
   */
  public static function started(Server $server): void
  {
    self::write($server, 'running');
  }

  /**
   * 标记停机开始并落盘状态
   *
   * @param Server $server 原生服务
   * @return void 在退出通知前关闭新任务和恢复入口
   */
  public static function stopping(Server $server): void
  {
    self::$isStopping?->set(1);
    self::$expectedUserProcesses?->set($server->stats()['user_worker_num'] ?? 2147483647);
    self::write($server, 'stopping');
  }

  /**
   * 停机结束时落盘最终回执
   *
   * @param Server $server 原生服务
   * @return StopResult 根据在途工作和用户进程确认判定的退出结果
   */
  public static function stopped(Server $server): StopResult
  {
    $hasActiveCallbacks = self::activeCount(true) + self::activeCount(false) > 0;
    $result = match (true) {
      $hasActiveCallbacks, self::pendingUserProcesses($server) > 0 => StopResult::Forced,
      self::expectedProcesses() !== count(self::$userProcesses[$server] ?? []) => StopResult::Unconfirmed,
      default => StopResult::Graceful,
    };
    return self::write($server, $result->value) ? $result : StopResult::Unconfirmed;
  }

  /**
   * 读取共享的预期用户进程数
   *
   * @return int|null 尚未收到停止回调时返回 null
   */
  private static function expectedProcesses(): ?int
  {
    $count = self::$expectedUserProcesses?->get();
    return $count === 2147483647 ? null : $count;
  }

  /**
   * 统计未确认排空的已登记进程
   *
   * 共享标记缺失表示用户进程尚未完成退出协议，不能将停机判为优雅完成。
   *
   * @param Server $server 原生服务
   * @return int 未确认排空的已登记进程数
   */
  private static function pendingUserProcesses(Server $server): int
  {
    return count(array_filter(self::$userProcesses[$server] ?? [], static fn (UserProcessShutdown $process): bool => !$process->isAcknowledged()));
  }

  /**
   * 读取与本次启动匹配的停机回执
   *
   * @param string $pidFile PID 文件路径
   * @param int $pid 本次主进程
   * @return array|null 匹配的运行回执
   */
  public static function read(string $pidFile, int $pid): ?array
  {
    $path = $pidFile . '.shutdown.json';
    if (!is_file($path)) { return null; }
    try {
      $data = json_decode((string)file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    } catch (Throwable $exception) {
      error_log('[Viswoole Shutdown] 停机回执不可用：' . $exception->getMessage());
      return null;
    }
    if (!is_array($data) || ($data['pid'] ?? null) !== $pid) { return null; }
    $identity = ServerProcessTree::identity($pid);
    if ($identity !== null && ($data['identity'] ?? null) !== $identity) { return null; }
    return $data;
  }

  /**
   * 原子写入停机回执
   *
   * @param Server $server 原生服务
   * @param string $status 生命周期状态
   * @return bool 是否成功原子替换回执
   */
  private static function write(Server $server, string $status): bool
  {
    $pidFile = $server->setting['pid_file'] ?? null;
    if (!is_string($pidFile) || $pidFile === '') { return false; }
    $data = ['pid' => $server->getMasterPid(), 'run_id' => self::$runId,
      'identity' => ServerProcessTree::identity($server->getMasterPid()), 'max_wait_time' => $server->setting['max_wait_time'],
      'reload_async' => $server->setting['reload_async'], 'status' => $status,
      'active_tasks' => self::activeCount(true), 'active_requests' => self::activeCount(false),
      'expected_user_processes' => self::expectedProcesses(),
      'tracked_user_processes' => count(self::$userProcesses[$server] ?? []),
      'pending_user_processes' => self::pendingUserProcesses($server),
    ];
    $path = $pidFile . '.shutdown.json';
    $temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
    try {
      if (file_put_contents($temporary, json_encode($data, JSON_THROW_ON_ERROR)) === false || !rename($temporary, $path)) {
        throw new ServerException("写入服务停机回执失败：$path");
      }
      return true;
    } catch (Throwable $exception) {
      // 回执不可写时不能阻止实际停机；命令端按“无法确认”报告，而非虚报正常完成。
      error_log('[Viswoole Shutdown] ' . $exception->getMessage());
      return false;
    } finally {
      if (is_file($temporary)) { unlink($temporary); }
    }
  }
}
