<?php

declare(strict_types=1);

/* 职责：验证独立真实 Worker 强杀、阻塞、执行超时和优雅退出；不访问业务服务。 */

namespace Viswoole\Tests\TaskQueue;

use PHPUnit\Framework\TestCase;
use Viswoole\Tests\TaskQueue\Support\ScenarioRunner;

require_once __DIR__ . '/Support/ScenarioRunner.php';

/**
 * Worker 故障恢复契约
 */
final class WorkerFaultTest extends TestCase
{
  /**
   * 强杀后替代 Worker 不继承在途计数
   *
   * @return void 停机仅统计当前实例
   */
  public function testKilledWorkerDoesNotPoisonShutdown(): void
  {
    $result = ScenarioRunner::run('worker-fault.php', 20);
    self::assertTrue($result['respawned']);
    self::assertSame('graceful', $result['status']);
    self::assertSame(0, $result['active_tasks']);
  }

  /**
   * 阻塞和无限等待任务由独立进程回收
   *
   * @return void HTTP Worker 与 Task Worker 都能重新启动
   */
  public function testHungWorkersAreReplaced(): void
  {
    $result = ScenarioRunner::run('worker-hang.php', 20);
    self::assertTrue($result['http_replaced']);
    self::assertTrue($result['task_replaced']);
    self::assertSame('graceful', $result['status']);
  }
  /**
   * 被 SIGSTOP 挂起的 Worker 仍能被独立监督进程回收
   *
   * @return void 不依赖被挂起进程自行处理定时器或信号
   */
  public function testStoppedWorkerIsReplaced(): void
  {
    $previous = getenv('WORKER_FAULT_HTTP_STOP');
    putenv('WORKER_FAULT_HTTP_STOP=1');
    try { $result = ScenarioRunner::run('worker-hang.php', 20); } finally { putenv($previous === false ? 'WORKER_FAULT_HTTP_STOP' : 'WORKER_FAULT_HTTP_STOP=' . $previous); }
    self::assertTrue($result['http_replaced']);
    self::assertTrue($result['task_replaced']);
    self::assertSame('graceful', $result['status']);
  }

  /**
   * 正常重载允许旧任务完成且不污染新实例
   *
   * @return void 重载和后续停机均正常排空
   */
  public function testReloadDrainsActiveTask(): void
  {
    $result = ScenarioRunner::run('worker-lifecycle.php', 15);
    self::assertTrue($result['reloaded']);
    self::assertSame(1, $result['completed']);
    self::assertSame(0, $result['active_tasks']);
    self::assertSame('graceful', $result['status']);
  }

  /**
   * 停机期间不清除强制中断的证据
   *
   * @return void 原生停机超时仍报告强停
   */
  public function testForcedShutdownKeepsInterruptedTaskEvidence(): void
  {
    $previous = getenv('WORKER_LIFECYCLE_FORCE');
    putenv('WORKER_LIFECYCLE_FORCE=1');
    try { $result = ScenarioRunner::run('worker-lifecycle.php', 15); } finally { putenv($previous === false ? 'WORKER_LIFECYCLE_FORCE' : 'WORKER_LIFECYCLE_FORCE=' . $previous); }
    self::assertSame(0, $result['completed']);
    self::assertGreaterThan(0, $result['active_tasks']);
    self::assertSame('forced', $result['status']);
  }
}
