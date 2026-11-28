<?php

declare(strict_types=1);

/* 职责：验证一次性容量定时器的Worker退出清理与常驻内存回收，不连接外部服务。 */

namespace Viswoole\Tests\TaskQueue;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use ReflectionProperty;
use Swoole\Coroutine;
use Swoole\Server;
use Viswoole\Core\Server\ServerEventHook;
use Viswoole\Core\Server\Task\TaskQueueCapacitySignal;
use Viswoole\Tests\TaskQueue\Support\ServerStub;

require_once __DIR__ . '/Support/ServerStub.php';
use Viswoole\Core\Server\Shutdown\ShutdownRuntime;
use Viswoole\Core\Server\Task\TaskQueueRecoveryTimer;

/**
 * 一次性容量唤醒的生命周期
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CapacityWakeTimerTest extends TestCase
{
  /**
   * Worker退出后待执行通知不得触发
   *
   * 不设置全局停机标记，单独覆盖reload退出而非整机停机。
   *
   * @return void 已排程和后续排程均被停止
   */
  public function testWorkerExitCancelsDeferredCallbacks(): void
  {
    ShutdownRuntime::prepare();
    Coroutine\run(function (): void {
      $calls = 0;
      TaskQueueRecoveryTimer::defer(2, static function () use (&$calls): void { $calls++; });
      TaskQueueRecoveryTimer::stop();
      self::assertFalse(ShutdownRuntime::isStopping());
      self::assertFalse(TaskQueueRecoveryTimer::defer(2, static function () use (&$calls): void { $calls++; }));
      Coroutine::sleep(0.01);
      self::assertSame(0, $calls);
    });
  }

  /**
   * 容量消息不能穿透应用IPC回调
   *
   * 应用先注册严格数组参数也不影响内部路由，普通业务消息仍原样分发。
   *
   * @return void 内部与业务回调各自执行一次
   */
  public function testInternalSignalDoesNotReachApplicationPipeHandlers(): void
  {
    $business = 0;
    $capacity = 0;
    ServerEventHook::addEvent('pipeMessage', static function (Server $server, int $source, array $message) use (&$business): void { $business++; });
    ServerEventHook::addCapacityHandler(static function (Server $server, int $source, TaskQueueCapacitySignal $message) use (&$capacity): void { $capacity++; });
    $handler = ServerEventHook::getEventHooks()['pipemessage'];
    $handler(ServerStub::get(), 1, new TaskQueueCapacitySignal());
    $handler(ServerStub::get(), 1, ['business' => true]);
    self::assertSame(1, $business);
    self::assertSame(1, $capacity);
  }

  /**
   * 已触发定时器身份不得无限累积
   *
   * @return void 全部回调执行后登记容器为空
   */
  public function testCompletedTimerIdsAreReleased(): void
  {
    ShutdownRuntime::prepare();
    Coroutine\run(function (): void {
      $calls = 0;
      for ($index = 0; $index < 100; $index++) {
        TaskQueueRecoveryTimer::defer(2, static function () use (&$calls): void { $calls++; });
      }
      Coroutine::sleep(0.02);
      self::assertSame(100, $calls);
      self::assertSame([], (new ReflectionProperty(TaskQueueRecoveryTimer::class, 'deferredIds'))->getValue());
      TaskQueueRecoveryTimer::stop();
    });
  }
}
