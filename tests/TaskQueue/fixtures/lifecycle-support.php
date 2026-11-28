<?php

declare(strict_types=1);

/* 职责：以真实 TaskManager 启动路径和 Swoole 定时器验证容错，独立进程隔离日志替身。 */

namespace Viswoole\Log\Facade {
  /**
   * 始终失败的日志后端，用于验证生产兜底出口。
   */
  final class Log
  {
    /**
     * @return void 注入日志故障
     */
    public static function task(mixed ...$arguments): void
    {
      throw new \RuntimeException('injected log failure');
    }
  }
}

namespace Viswoole\Core\Server\Task {
  /**
   * 固定随机边界，确保测试正延时的下界，而不是依赖随机抽中。
   * @param int $minimum 随机下界
   * @param int $maximum 随机上界
   * @return int 下界
   */
  function random_int(int $minimum, int $maximum): int
  {
    $GLOBALS['queueTimerMinimum'] = $minimum;
    if ($minimum > $maximum) { throw new \ValueError('invalid timer range'); }
    return $minimum;
  }
}

namespace {
  require __DIR__ . '/bootstrap.php';

  /**
   * 只提供启动所需配置，仍由生产 taskQueue() 解析租约和日志。
   */
  final class LifecycleConfig extends \Viswoole\Core\Config
  {
    public function __construct() {}

    /**
     * @return mixed 测试配置
     */
    public function get(?string $name = null, mixed $default = null): mixed
    {
      return $name === 'task.lease_seconds' ? 1 : $default;
    }
  }

  /**
   * 商店为空时模拟配置故障，提供商店时保持原驱动路径。
   */
  final class LifecycleCache extends \Viswoole\Cache\CacheManager
  {
    /**
     * @param ?\Viswoole\Cache\Contract\CacheDriverInterface $testStore 测试注入的缓存商店，为 null 时模拟商店解析故障
     */
    public function __construct(private readonly ?\Viswoole\Cache\Contract\CacheDriverInterface $testStore = null) {}

    /**
     * @return \Viswoole\Cache\Contract\CacheDriverInterface 测试商店
     */
    public function store(?string $name = null): \Viswoole\Cache\Contract\CacheDriverInterface
    {
      return $this->testStore ?? throw new \RuntimeException('injected store failure');
    }
  }

  /**
   * 不连接 Redis，模拟到期索引查询故障。
   */
  final class LifecycleBrokenRedis extends \Viswoole\Cache\Driver\Redis
  {
    /**
     * 提供无网络依赖的测试时钟
     *
     * 恢复器先固定时间窗口；不能在到期索引故障注入之前意外访问真实Redis。
     *
     * @return float 当前测试时间
     */
    public function now(): float
    {
      return microtime(true);
    }

    /**
     * 返回无在途任务，不连接 Redis，保留真实到期扫描故障路径。
     * @param string $instanceId 节点身份
     * @return int 固定零
     */
    public function getQueueAssignmentCount(string $instanceId): int { return 0; }

    /**
     * 注入到期扫描故障
     *
     * 接受完整驱动窗口参数，保持真实恢复入口的失败语义。
     *
     * @param int $limit 单轮查询上限
     * @param int $offset 扫描偏移
     * @param float|null $dueBefore 固定窗口上界
     * @return array 始终抛出索引查询错误
     * @throws \RuntimeException 固定注入的查询故障
     */
    public function getDueQueue(int $limit = 100, int $offset = 0, ?float $dueBefore = null): array
    {
      throw new \RuntimeException('injected scan failure');
    }
  }

  /**
   * 运行真实注册的 workerStart 回调，不启动监听服务。
   * @param LifecycleCache $cache 商店依赖
   * @param \Swoole\Server $server 测试服务对象
   * @return void
   */
  function invokeWorkerStart(LifecycleCache $cache, \Swoole\Server $server): void
  {
    new \Viswoole\Core\Server\Task\TaskManager($cache, new LifecycleConfig());
    $hooks = (new \ReflectionProperty(\Viswoole\Core\Server\ServerEventHook::class, 'handles'))->getValue();
    $callback = end($hooks['workerstart']);
    $callback($server, 0);
  }

}
