<?php

declare(strict_types=1);

/* 文件职责：验证同一执行上下文内 Redis 通道的会话与锁归属。 */

namespace Viswoole\Tests\Cache;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Viswoole\Cache\Driver\Redis;

use function Swoole\Coroutine\run;

/**
 * Redis 通道上下文隔离回归
 */
final class RedisStoreIsolationTest extends TestCase
{
  /**
   * 验证显式会话只在所属通道内复用
   *
   * 关闭日志通道后，业务缓存和任务通道仍持有各自的原生连接。
   *
   * @param bool $coroutine 是否在 Swoole 协程内运行
   * @return void 三路连接使用正确的逻辑库并独立归还
   */
  #[DataProvider('executionModes')]
  public function testConnectionsAreScopedToStores(bool $coroutine): void
  {
    $check = static function (): array {
      $host = getenv('REDIS_HOST') ?: 'host.docker.internal';
      $cache = new Redis($host, db_index: 0, pool_max_size: 1);
      $tasks = new Redis($host, db_index: 1, pool_max_size: 1);
      $logs = new Redis($host, db_index: 2, pool_max_size: 1);
      try {
        $cacheConnection = $cache->connect();
        $taskConnection = $tasks->connect();
        $logConnection = $logs->connect();
        $databases = [$cacheConnection->getDBNum(), $taskConnection->getDBNum(), $logConnection->getDBNum()];
        // 串库时继续关闭其他通道会耗尽错误归还的池，先报告实际选择的库。
        if ($databases !== [0, 1, 2]) {
          return [$databases, false, false];
        }
        $logs->close();
        return [$databases, $cacheConnection === $cache->connect(), $taskConnection === $tasks->connect()];
      } finally {
        $logs->close();
        $tasks->close();
        $cache->close();
      }
    };

    if ($coroutine) {
      $observed = null;
      run(static function () use ($check, &$observed): void {
        $observed = $check();
      });
    } else {
      $observed = $check();
    }
    self::assertSame([[0, 1, 2], true, true], $observed);
  }

  /**
   * 验证关闭另一通道不会自动释放本地锁
   *
   * 两个通道故意访问同一逻辑库，确保测试检查的是锁归属。
   *
   * @return void 本通道仍能释放自己持有的锁
   */
  public function testCloseOnlyReleasesItsOwnLocks(): void
  {
    $unlocked = false;
    run(static function () use (&$unlocked): void {
      $host = getenv('REDIS_HOST') ?: 'host.docker.internal';
      $owner = new Redis($host);
      $other = new Redis($host);
      $lock = $owner->lock('store-lock-' . bin2hex(random_bytes(8)), autoUnlock: true);
      try {
        $other->close();
        $unlocked = $owner->unlock($lock);
      } finally {
        $owner->close();
      }
    });
    self::assertTrue($unlocked);
  }

  /**
   * 提供协程和 CLI 两种复用场景
   *
   * @return array<string,array{bool}> 上下文模式
   */
  public static function executionModes(): array
  {
    return ['协程' => [true], 'CLI' => [false]];
  }
}
