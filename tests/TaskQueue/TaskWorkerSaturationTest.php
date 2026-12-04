<?php

declare(strict_types=1);

/* 文件职责：以生产 TaskManager 和真实进程验证突发投递、协程并发及任务唯一完成。 */

namespace Viswoole\Tests\TaskQueue;

use PHPUnit\Framework\TestCase;
use Redis;
use Viswoole\Tests\TaskQueue\Support\ClusterNode;

require_once __DIR__ . '/Support/ClusterNode.php';

/**
 * 五个任务进程同时繁忙时的可靠任务投递。
 */
final class TaskWorkerSaturationTest extends TestCase
{
  /**
   * 核对七个任务各自的投递、开始和完成时刻
   *
   * 首批处理器先同步占用进程，随后让出协程。多出的两个任务应在进程可接收时进入，
   * 且可以先于首批处理器完成而开始。
   *
   * @return void 全部任务各执行一次，且原生调度无告警
   */
  public function testBurstWaitsForWorkersToAcceptMoreCoroutines(): void
  {
    $prefix = 'worker-burst:' . bin2hex(random_bytes(8)) . ':';
    $trace = tempnam(sys_get_temp_dir(), 'task-burst-');
    $redis = new Redis();
    $redis->connect(getenv('QUEUE_TEST_REDIS_HOST') ?: '127.0.0.1');
    $node = new ClusterNode('burst', $prefix, $trace);
    try {
      $deadline = microtime(true) + 10;
      while ($node->request('/') === null && microtime(true) < $deadline) { usleep(10000); }
      $submission = $node->request('/enqueue?count=7&duration=0.7');
      $ids = $submission['ids'];
      while ($redis->hLen($prefix . 'results') < 7 && microtime(true) < $deadline) { usleep(10000); }
      $events = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($trace));
      foreach ($ids as $id) {
        $rows = array_values(array_filter($events, static fn (array $row): bool => $row['id'] === $id));
        self::assertSame(['dispatch', 'start', 'finish'], array_column($rows, 'phase'));
        self::assertLessThan($rows[1]['ns'], $rows[0]['ns']);
        self::assertLessThan($rows[2]['ns'], $rows[1]['ns']);
      }
      self::assertCount(7, array_unique($ids));
      $starts = array_filter($events, static fn (array $row): bool => $row['phase'] === 'start');
      self::assertCount(5, array_unique(array_column($starts, 'worker')));
      $finishes = array_filter($events, static fn (array $row): bool => $row['phase'] === 'finish');
      self::assertLessThan(min(array_column($finishes, 'ns')), max(array_column($starts, 'ns')));
      // 原生 master 在定时回调中打印调度告警，等过完整节拍后再读日志。
      usleep(1100000);
      self::assertSame($submission['pid'], $node->request('/')['pid'], '处理容量通知后 HTTP Worker 应保持原 PID');
      $unexpected = preg_grep('/ERRNO 9007/', explode("\n", $node->log()), PREG_GREP_INVERT);
      self::assertDoesNotMatchRegularExpression('/WARNING|ERROR|Deprecated:|Fatal error:/i', implode("\n", $unexpected));
      self::assertDoesNotMatchRegularExpression('/ERRNO 9007|No idle task worker/', $node->log(), file_get_contents($trace));
      foreach ($events as $event) {
        if ($event['phase'] === 'dispatch') { self::assertGreaterThan(0, $event['idle']); }
      }
    } finally {
      $node->close();
      unlink($trace);
      $keys = $redis->keys($prefix . '*');
      if ($keys !== []) { $redis->del(...$keys); }
    }
  }
}
