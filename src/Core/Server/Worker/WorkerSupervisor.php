<?php

declare(strict_types=1);

/* 职责：独立于 Worker 事件循环检测挂死并回收进程；任务重试仍由可靠队列负责。 */

namespace Viswoole\Core\Server\Worker;

use InvalidArgumentException;
use RuntimeException;
use Swoole\Process;
use Swoole\Timer;
use Swoole\Event;
use Swoole\Server;
use Viswoole\Core\Server\Shutdown\ShutdownRuntime;
use Viswoole\Core\Server\Shutdown\UserProcessOptions;
use Viswoole\Core\Server\Shutdown\UserProcessShutdown;

/**
 * 注册受停机协议管理的轻量 Worker 看门狗
 */
final class WorkerSupervisor
{
  /**
   * 在 fork 前装配共享观测和独立监督进程
   *
   * 心跳默认 30 秒，任务执行默认 300 秒；设为 0 可分别关闭超时回收。
   * 回收会中断同一 Worker 内所有回调，因此业务仍必须保证幂等。
   *
   * @param Server $server 原生服务
   * @param array{heartbeat_seconds?: int, task_seconds?: int} $options 超时秒数
   * @return void 监控已注册
   * @throws InvalidArgumentException 配置不是非负整数
   * @throws RuntimeException 原生用户进程注册失败
   */
  public static function prepare(Server $server, array $options = []): void
  {
    $heartbeat = self::seconds($options, 'heartbeat_seconds', 30);
    $task = self::seconds($options, 'task_seconds', 300);
    $size = max(128, ((int)($server->setting['worker_num'] ?? 1) + (int)($server->setting['task_worker_num'] ?? 0)) * 4);
    WorkerActivity::prepare($size, $task);
    $id = ShutdownRuntime::registerUserProcess(
      $server,
      static function (Process $process, UserProcessShutdown $receipt) use ($server, $heartbeat): void {
        $timer = Timer::tick(100, static function (int $timer) use ($server, $heartbeat, $receipt): void {
          if (ShutdownRuntime::isStopping()) {
            Timer::clear($timer);
            $receipt->acknowledge();
            Event::exit();
            return;
          }
          self::inspect($server, $heartbeat);
        });
        Process::signal(SIGTERM, static function () use ($receipt, $timer): void {
          Timer::clear($timer);
          $receipt->acknowledge();
          Event::exit();
        });
        Event::wait();
      },
      new UserProcessOptions(pipeType: 0)
    );
    if ($id === false) { throw new RuntimeException('Worker 监督进程注册失败'); }
  }

  /**
   * 检查独立实例，先确认原生槽位身份再发终止信号
   *
   * 停机期间保留中断任务的证据，不清理计数，也不与原生排空流程竞争。
   *
   * @param Server $server 原生服务
   * @param int $heartbeatSeconds 心跳停滞上限
   * @return void 失效实例已清理或终止
   */
  public static function inspect(Server $server, int $heartbeatSeconds): void
  {
    $table = WorkerActivity::table();
    foreach ($table ?? [] as $key => $row) {
      if (ShutdownRuntime::isStopping()) { return; }
      if (!Process::kill($row['pid'], 0)) {
        $table->del((string)$key);
        continue;
      }
      $now = WorkerActivity::now();
      $isStalled = $heartbeatSeconds > 0 && !$row['retiring'] && $now - $row['heartbeat'] > $heartbeatSeconds;
      $isExpired = $row['deadline'] > 0 && $now >= $row['deadline'];
      if (!$isStalled && !$isExpired) { continue; }
      // 重载期间同一 Worker 编号可能已有新实例，不能凭旧槽位误杀替代进程。
      if ($server->getWorkerPid($row['worker']) !== $row['pid']) { continue; }
      error_log('[Viswoole Worker] 回收 PID ' . $row['pid'] . ($isExpired ? '：任务执行超时' : '：心跳停滞'));
      if (!Process::kill($row['pid'], SIGKILL)) { error_log('[Viswoole Worker] 终止信号发送失败'); }
    }
  }

  /**
   * 严格读取配置，不将错误字符串转成零而悄悄禁用保护
   *
   * @param array $options 用户选项
   * @param string $key 配置键
   * @param int $default 默认秒数
   * @return int 非负秒数
   * @throws InvalidArgumentException 配置无效
   */
  private static function seconds(array $options, string $key, int $default): int
  {
    $value = $options[$key] ?? $default;
    if (!is_int($value) || $value < 0) { throw new InvalidArgumentException('无效 Worker 监控配置：' . $key); }
    return $value;
  }
}
