<?php

declare(strict_types=1);

/* 职责：合并Task Worker容量释放通知并发送本机IPC，不承载任务或修改队列状态。 */

namespace Viswoole\Core\Server\Task;

use Swoole\Server;
use Throwable;
use Viswoole\Core\Server\Shutdown\ShutdownRuntime;
use WeakMap;

/**
 * 框架内部容量提示及发送边界
 */
final class TaskQueueCapacitySignal
{
  /**
   * @var WeakMap<Server,int>|null 当前进程各服务待发送的合并定时器
   */
  private static ?WeakMap $pending = null;

  /**
   * 合并成功释放容量后的通知
   *
   * Redis已提交的结果不依赖IPC；失败仅留痕，由原有周期扫描兜底。
   *
   * @param Server $server 当前Task Worker所属服务
   * @return void 通知已安排或因停机跳过
   */
  public static function notify(Server $server): void
  {
    if (!$server->taskworker || ShutdownRuntime::isStopping()) { return; }
    self::$pending ??= new WeakMap();
    if (isset(self::$pending[$server])) { return; }
    try {
      $timer = TaskQueueRecoveryTimer::defer(2, static function () use ($server): void {
        unset(self::$pending[$server]);
        if (ShutdownRuntime::isStopping()) { return; }
        try {
          if (!$server->sendMessage(new self(), 0)) {
            TaskQueueLog::write('容量释放通知发送失败，等待周期领取');
          }
        } catch (Throwable $error) {
          TaskQueueLog::write('容量释放通知异常，等待周期领取', ['exception' => (string)$error]);
        }
      });
      if ($timer === false) {
        // Worker退出后的停排保护同样返回false，静默跳过，只对真实创建故障留痕。
        if (!TaskQueueRecoveryTimer::isStopped()) { TaskQueueLog::write('容量释放通知定时器创建失败，等待周期领取'); }
        return;
      }
      self::$pending[$server] = $timer;
    } catch (Throwable $error) {
      TaskQueueLog::write('容量释放通知安排失败，等待周期领取', ['exception' => (string)$error]);
    }
  }
}
