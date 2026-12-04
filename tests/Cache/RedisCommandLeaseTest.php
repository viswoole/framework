<?php

declare(strict_types=1);

/* 文件职责：在隔离 Redis 的单连接池中验证普通命令归还与显式会话独占。 */

namespace Viswoole\Tests\Cache;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Redis as NativeRedis;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Viswoole\Cache\Driver\Redis;

use function Swoole\Coroutine\run;

/**
 * Redis 命令与会话的连接生命周期回归
 */
final class RedisCommandLeaseTest extends TestCase
{
  /**
   * 验证普通读取在调用协程仍活跃时归还唯一连接
   *
   * 第二个协程必须能够在第一个协程显式清理前独立完成读取。
   *
   * @param bool $invalidCommand 是否让 phpredis 拒绝缺少成员的集合命令
   * @return void 两次读取完成且池未耗尽
   */
  #[DataProvider('commandOutcomes')]
  public function testReadReturnsConnectionBeforeCoroutineEnds(bool $invalidCommand): void
  {
    $cache = new Redis(getenv('REDIS_HOST') ?: 'host.docker.internal', pool_max_size: 1);
    $key = 'lease-test-' . bin2hex(random_bytes(8));
    $second = null;
    $wasRejected = false;
    run(static function () use ($cache, $key, $invalidCommand, &$second, &$wasRejected): void {
      try {
        if ($invalidCommand) {
          $cache->sAddArray($key, []);
        } else {
          $cache->get($key);
        }
      } catch (\ArgumentCountError) {
        $wasRejected = true;
      }
      $done = new Channel(1);
      Coroutine::create(static function () use ($cache, $key, $done): void {
        $done->push($cache->get($key, 'miss'));
      });
      try {
        $second = $done->pop(1);
      } finally {
        $cache->close();
      }
    });
    self::assertSame($invalidCommand, $wasRejected);
    self::assertSame('miss', $second);
  }

  /**
   * 覆盖 Redis 命令的正常和异常出口
   *
   * @return array<string,array<int,bool>> 是否触发原生参数异常
   */
  public static function commandOutcomes(): array
  {
    return ['正常返回' => [false], '命令异常' => [true]];
  }

  /**
   * 验证显式会话内的普通命令与原生队列使用同一连接
   *
   * 交错一个独立读取，必须等持有者执行 EXEC 并释放连接后才能完成。
   *
   * @param int $mode Redis 事务或流水线模式
   * @return void 两条命令在同一会话执行且连接正确归还
   */
  #[DataProvider('sessionModes')]
  public function testExplicitSessionStaysPinned(int $mode): void
  {
    $cache = new Redis(getenv('REDIS_HOST') ?: 'host.docker.internal', pool_max_size: 1);
    $key = 'lease-test-' . bin2hex(random_bytes(8));
    $observed = [];
    run(static function () use ($cache, $key, $mode, &$observed): void {
      $connection = $cache->connect();
      $connection->multi($mode);
      $cache->has($key);
      $cache->eval("return redis.call('EXISTS', KEYS[1])", [$key], 1);
      $connection->exists($key);
      $done = new Channel(1);
      Coroutine::create(static function () use ($cache, $key, $done): void {
        $done->push($cache->get($key, 'miss'));
      });
      $observed[] = $done->isEmpty();
      $observed[] = $connection === $cache->connect();
      $observed[] = $connection->exec();
      $cache->close();
      $observed[] = $done->pop(1);
    });
    self::assertSame([true, true, [0, 0, 0], 'miss'], $observed);
  }

  /**
   * 验证 CLI 的显式批处理不会插入健康探测命令
   *
   * 普通读取复用已开启的会话，EXEC 的回复仅对应调用方排入的命令。
   *
   * @param int $mode 原生事务或流水线模式
   * @return void 显式会话在命令间持续有效
   */
  #[DataProvider('sessionModes')]
  public function testCliSessionKeepsItsCommandSequence(int $mode): void
  {
    $cache = new Redis(getenv('REDIS_HOST') ?: 'host.docker.internal', pool_max_size: 1);
    $connection = $cache->connect();
    try {
      $connection->multi($mode);
      $cache->has('lease-test-' . bin2hex(random_bytes(8)));
      self::assertSame($connection, $cache->connect());
      self::assertSame([0], $connection->exec());
    } finally {
      $cache->close();
    }
  }

  /**
   * 列出依赖同一原生连接的两种批处理
   *
   * @return array<string,array<int,int>> phpredis 会话模式
   */
  public static function sessionModes(): array
  {
    return ['事务' => [NativeRedis::MULTI], '流水线' => [NativeRedis::PIPELINE]];
  }
}
