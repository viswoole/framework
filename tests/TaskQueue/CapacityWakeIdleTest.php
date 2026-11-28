<?php

declare(strict_types=1);

/* 职责：验证容量补位空扫描不能提前将周期兜底降为空闲节流。 */

namespace Viswoole\Tests\TaskQueue;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use QueueTestRedis;
use ReflectionProperty;
use Swoole\Coroutine;
use Swoole\Timer;
use Viswoole\Core\Config;
use Viswoole\Core\Server\Shutdown\ShutdownRuntime;
use Viswoole\Core\Server\Task\TaskManager;
use Viswoole\Core\Server\Task\TaskQueue;
use Viswoole\Core\Server\Task\TaskQueueCapacitySignal;
use Viswoole\Tests\TaskQueue\Support\CapacityWakeServer;
use Viswoole\Tests\TaskQueue\Support\CapacityWakeManager;

require_once __DIR__ . '/fixtures/bootstrap.php';
require_once __DIR__ . '/Support/CapacityWakeHarness.php';

/**
 * 容量事件与空闲周期的交互回归
 */
final class CapacityWakeIdleTest extends TestCase
{
  /**
   * 补位暂时无任务时仍保留下一个周期检查
   *
   * 新任务可能在紧随ACK之后到达，容量事件不能抢先把活跃100ms兜底变成一秒等待。
   *
   * @return void 容量补位不进入空闲，正常周期空扫描仍可进入空闲
   */
  #[RunInSeparateProcess]
  #[PreserveGlobalState(false)]
  public function testEmptyCapacityScanDoesNotDelayNextPeriodicCheck(): void
  {
    $prefix = 'wake-idle:' . bin2hex(random_bytes(8)) . ':';
    $store = new QueueTestRedis($prefix);
    ShutdownRuntime::prepare();
    $server = new CapacityWakeServer('127.0.0.1', 0);
    $config = $this->createMock(Config::class);
    $config->method('get')->willReturn(1);
    $manager = new CapacityWakeManager(new TaskQueue($store), $config);
    try {
      $observed = [];
      Coroutine\run(function () use ($manager, $server, &$observed): void {
        $next = new ReflectionProperty(TaskManager::class, 'nextQueueScanAt');
        $manager->signal($server, 1, new TaskQueueCapacitySignal());
        Coroutine::sleep(0.02);
        $observed['rounds'] = $manager->rounds;
        $observed['wakeNext'] = $next->getValue($manager);
        $manager->tick($server);
        $observed['periodicNext'] = $next->getValue($manager);
        $observed['now'] = microtime(true);
      });
      self::assertSame(1, $observed['rounds']);
      self::assertSame(0.0, $observed['wakeNext'], 'ACK补位空扫描不能提前启动一秒空闲节流');
      self::assertGreaterThan($observed['now'] + 0.8, $observed['periodicNext']);
    } finally {
      Timer::clearAll();
      $keys = $store->connect()->keys($prefix . '*');
      if ($keys !== []) { $store->connect()->del($keys); }
    }
  }
}
