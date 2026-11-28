<?php

declare(strict_types=1);

/* 职责：验证容量提示合并、ACK边界、IPC故障及忙碌期间的补位，不启动业务服务。 */

namespace Viswoole\Tests\TaskQueue;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use QueueTestRedis;
use ReflectionProperty;
use Swoole\Coroutine;
use Swoole\Server\Task;
use Swoole\Timer;
use Viswoole\Core\Config;
use Viswoole\Core\Server\Shutdown\ShutdownRuntime;
use Viswoole\Core\Server\Task\TaskManager;
use Viswoole\Core\Server\Task\TaskQueue;
use Viswoole\Core\Server\Task\TaskQueueConsumer;
use Viswoole\Core\Server\Task\TaskQueueCapacitySignal;
use Viswoole\Tests\TaskQueue\Support\CapacityWakeServer;
use Viswoole\Tests\TaskQueue\Support\CapacityWakeManager;

require_once __DIR__ . '/fixtures/bootstrap.php';
require_once __DIR__ . '/Support/CapacityWakeHarness.php';

/**
 * 容量释放驱动领取的回归
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CapacityWakeupTest extends TestCase
{
  /**
   * @var QueueTestRedis 独立命名空间存储
   */
  private QueueTestRedis $store;
  /**
   * @var string 独立键前缀
   */
  private string $prefix;
  /**
   * @var CapacityWakeServer 本机服务桩
   */
  private CapacityWakeServer $server;

  /**
   * 建立独立存储与服务
   *
   * @return void 本用例已准备
   */
  protected function setUp(): void
  {
    ShutdownRuntime::prepare();
    $this->prefix = 'capacity-wake:' . bin2hex(random_bytes(8)) . ':';
    $this->store = new QueueTestRedis($this->prefix);
    $this->server = new CapacityWakeServer('127.0.0.1', 0);
  }

  /**
   * 清理本用例定时器与键
   *
   * @return void 资源已回收
   */
  protected function tearDown(): void
  {
    Timer::clearAll();
    $keys = $this->store->connect()->keys($this->prefix . '*');
    if ($keys !== []) { $this->store->connect()->del($keys); }
  }

  /**
   * 同一Worker的密集释放只发一次消息
   *
   * @return void 发送已合并且IPC目标为Worker0
   */
  public function testSenderCoalescesCapacityHints(): void
  {

    Coroutine\run(function (): void {
      $this->server->taskworker = true;
      for ($index = 0; $index < 20; $index++) { TaskQueueCapacitySignal::notify($this->server); }
      Coroutine::sleep(0.02);
      self::assertCount(1, $this->server->messages);
    });
  }

  /**
   * 业务返回null也在ACK成功后提示
   *
   * @return void ACK成功和失败对应不同通知结果
   */
  public function testOnlyConfirmedAckNotifiesAndIpcFailureCannotUndoAck(): void
  {

    Coroutine\run(function (): void {
      $this->server->taskworker = true;
      $this->server->worker_id = 1;
      $this->server->hasSendFailure = true;
      $queue = new TaskQueue($this->store);
      $id = $this->enqueue($queue);
      $queue->dispatch($id, static fn (): int => 1, ['instanceId' => 'wake', 'capacity' => 1]);
      $task = new Task();
      $task->data = $queue->delivery($id);
      $result = new TaskQueueConsumer($queue, 'wake')->execute($task, $this->server, [
        'validate' => static function (): void {}, 'handle' => static fn (): mixed => null,
      ]);
      self::assertNull($result);
      self::assertNull($this->store->getQueueMetadata($id));
      Coroutine::sleep(0.02);
      self::assertCount(1, $this->server->messages);
      self::assertSame(0, $queue->assignedCount('wake'));
    });
  }

  /**
   * 领取期间收到提示不能丢失或重入
   *
   * @return void 轮次结束后恰好安排一次补位
   */
  public function testReceiverDefersWhileBusyAndCoalescesMessages(): void
  {

    Coroutine\run(function (): void {
      $queue = new TaskQueue($this->store);
      $this->enqueue($queue);
      $config = $this->createMock(Config::class);
      $config->method('get')->willReturn(1);
      $manager = new CapacityWakeManager($queue, $config);
      $busy = new ReflectionProperty(TaskManager::class, 'isQueueDispatching');
      $busy->setValue($manager, true);
      for ($index = 0; $index < 20; $index++) { $manager->signal($this->server, 1, new TaskQueueCapacitySignal()); }
      self::assertSame(0, $manager->rounds);
      $busy->setValue($manager, false);
      $manager->signal($this->server, 1, new TaskQueueCapacitySignal());
      Coroutine::sleep(0.02);
      self::assertSame(1, $manager->rounds);
      self::assertSame(1, $this->server->deliveries);
    });
  }

  /**
   * 无关来源与停机消息不能领取
   *
   * @return void 未创建领取轮次
   */
  public function testUnrelatedMessagesAndShutdownAreIgnored(): void
  {

    Coroutine\run(function (): void {
      $config = $this->createMock(Config::class);
      $manager = new CapacityWakeManager(new TaskQueue($this->store), $config);
      $manager->signal($this->server, 1, ['capacity' => true]);
      $manager->signal($this->server, 0, new TaskQueueCapacitySignal());
      $manager->signal($this->server, 3, new TaskQueueCapacitySignal());
      $manager->signal($this->server, 1, new TaskQueueCapacitySignal());
      (new ReflectionProperty(ShutdownRuntime::class, 'isStopping'))->getValue()->set(1);
      Coroutine::sleep(0.02);
      self::assertSame(0, $manager->rounds);
    });
  }

  /**
   * ACK未提交时不能发布容量已释放提示
   *
   * @return void 在途租约仍保留且没有通知
   */
  public function testUnconfirmedAckDoesNotNotify(): void
  {
    Coroutine\run(function (): void {
      $this->server->taskworker = true;
      $this->server->worker_id = 1;
      $queue = new TaskQueue($this->store);
      $id = $this->enqueue($queue);
      $queue->dispatch($id, static fn (): int => 1, ['instanceId' => 'wake', 'capacity' => 1]);
      $task = new Task();
      $task->data = $queue->delivery($id);
      $result = new TaskQueueConsumer($queue, 'wake')->execute($task, $this->server, [
        'validate' => static function (): void {},
        'handle' => function (): void { $this->store->hasUpdateFailure = true; },
      ]);
      Coroutine::sleep(0.02);
      self::assertFalse($result);
      self::assertCount(0, $this->server->messages);
      self::assertSame(1, $queue->assignedCount('wake'));
    });
  }

  /**
   * 确认失败释放容量也通知补位
   *
   * @return void 失败交由框架退避且容量提示已发送
   */
  public function testCommittedFailureNotifies(): void
  {
    Coroutine\run(function (): void {
      $this->server->taskworker = true;
      $this->server->worker_id = 1;
      $queue = new TaskQueue($this->store);
      $id = $this->enqueue($queue);
      $queue->dispatch($id, static fn (): int => 1, ['instanceId' => 'wake', 'capacity' => 1]);
      $task = new Task();
      $task->data = $queue->delivery($id);
      new TaskQueueConsumer($queue, 'wake')->execute($task, $this->server, [
        'validate' => static function (): void {},
        'handle' => static fn (): never => throw new \RuntimeException('synthetic failure'),
      ]);
      Coroutine::sleep(0.02);
      self::assertCount(1, $this->server->messages);
      self::assertSame(0, $queue->assignedCount('wake'));
      self::assertSame('retry', $this->store->getQueueMetadata($id)['queueState']);
    });
  }

  /**
   * 真正领取中的提示由finally推进
   *
   * @return void 无额外消息也会在当前轮结束后补查一次
   */
  public function testHintDuringClaimIsNotLost(): void
  {
    Coroutine\run(function (): void {
      $queue = new TaskQueue($this->store);
      $this->enqueue($queue);
      $config = $this->createMock(Config::class);
      $config->method('get')->willReturn(1);
      $manager = new CapacityWakeManager($queue, $config);
      $this->store->beforeUpdate = function () use ($manager): void {
        $manager->signal($this->server, 1, new TaskQueueCapacitySignal());
      };
      $manager->tick($this->server);
      self::assertSame(1, $manager->rounds);
      Coroutine::sleep(0.02);
      self::assertSame(2, $manager->rounds);
      self::assertSame(1, $this->server->deliveries);
    });
  }

  /**
   * 容量通知不能绕过存储错误退避
   *
   * @return void 通知不触发额外扫描，原有周期仍可恢复
   */
  public function testBackoffIsPreservedAndPeriodicScanStillWorks(): void
  {
    Coroutine\run(function (): void {
      $queue = new TaskQueue($this->store);
      $this->enqueue($queue);
      $config = $this->createMock(Config::class);
      $config->method('get')->willReturn(1);
      $manager = new CapacityWakeManager($queue, $config);
      (new ReflectionProperty(TaskManager::class, 'isQueueBackoff'))->setValue($manager, true);
      (new ReflectionProperty(TaskManager::class, 'nextQueueScanAt'))->setValue($manager, microtime(true) + 1);
      $manager->signal($this->server, 1, new TaskQueueCapacitySignal());
      Coroutine::sleep(0.02);
      self::assertSame(0, $manager->rounds);
      (new ReflectionProperty(TaskManager::class, 'nextQueueScanAt'))->setValue($manager, 0);
      $manager->tick($this->server);
      self::assertSame(1, $this->server->deliveries);
    });
  }

  /**
   * 登记本用例的即时任务
   *
   * @param TaskQueue $queue 真实队列
   * @return string 受理身份
   */
  private function enqueue(TaskQueue $queue): string
  {
    return $queue->enqueue(['topic' => 'known', 'data' => [], 'dispatch_time' => microtime(true), 'expire' => null], 'producer:0', true);
  }
}
