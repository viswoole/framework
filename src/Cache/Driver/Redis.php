<?php

/**
 * 职责：提供 Redis 缓存及原子能力，按运行上下文管理连接；不决定任务重试策略。
 */
/*
 *  +----------------------------------------------------------------------
 *  | Viswoole [基于swoole开发的高性能快速开发框架]
 *  +----------------------------------------------------------------------
 *  | Copyright (c) 2024 https://viswoole.com All rights reserved.
 *  +----------------------------------------------------------------------
 *  | Licensed ( http://www.apache.org/licenses/LICENSE-2.0 )
 *  +----------------------------------------------------------------------
 *  | Author: ZhuChongLin <8210856@qq.com>
 *  +----------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Viswoole\Cache\Driver;

use DateTime;
use Override;
use RedisException;
use Swoole\Coroutine\System;
use Viswoole\Cache\Contract\QueueStoreInterface;
use Viswoole\Cache\Contract\RedisScriptExecutor;
use Viswoole\Cache\Driver;
use Viswoole\Cache\Driver\Redis\AtomicOperations;
use Viswoole\Cache\Driver\Redis\QueueOperations;
use Viswoole\Cache\Driver\Redis\QueueInspection;
use Viswoole\Cache\Driver\Redis\QueueQuarantine;
use Viswoole\Cache\Driver\Redis\QueueRecord;
use Viswoole\Cache\Driver\Redis\QueueSchedule;
use Viswoole\Cache\Exception\CacheErrorException;
use Viswoole\Cache\RedisConfig;
use Viswoole\Cache\RedisPool;
use Viswoole\Core\Coroutine;
use Viswoole\Core\Server\ProcessRole;

/**
 * 基于 Redis 的缓存驱动，通过连接池管理 Redis 连接并提供缓存操作
 *
 * 利用 Redis 原生命令实现 TTL、原子自增/自减、分布式锁等能力，
 * 通过 RedisPool 实现协程安全的连接复用。数组集合操作使用 Redis Set 实现。
 *
 * @see Driver
 * @see RedisPool
 */
class Redis extends Driver implements QueueStoreInterface, RedisScriptExecutor
{
  use AtomicOperations;
  use QueueOperations;
  use QueueInspection;
  use QueueSchedule;
  use QueueQuarantine;

  /**
   * 协程上下文键：当前协程持有的连接实例
   *
   * 驱动为全局单例，连接必须按协程隔离：并发协程共用一条连接会导致
   * Redis 协议读写错乱（请求串包/挂死），故存协程上下文而非实例属性
   */
  private const string CONTEXT_CONNECTION_KEY = 'cache.redis.connection';
  /**
   * 协程上下文键：当前协程持有的锁列表
   *
   * 与连接同理，锁的持有记录必须按协程隔离，否则并发协程会误释放彼此的锁
   */
  private const string CONTEXT_LOCK_LIST_KEY = 'cache.redis.lock_list';
  /**
   * @var RedisPool Redis 连接池，负责协程间连接的借出与归还
   */
  private readonly RedisPool $pool;

  /**
   * 初始化 Redis 缓存驱动并创建连接池
   *
   * @param string $host Redis 服务器地址
   * @param int $port Redis 服务器端口
   * @param string $password 认证密码，空字符串表示无密码
   * @param int $db_index Redis 数据库索引（0-15）
   * @param float $timeout 连接超时时间（秒）
   * @param int $retry_interval 重连等待间隔（毫秒）
   * @param float $read_timeout 读取超时时间（秒）
   * @param string $prefix 缓存键前缀
   * @param string $tag_prefix 标签键前缀标识
   * @param int $expire 默认过期时间（秒），0 表示永不过期
   * @param string $tag_store 标签仓库键名，不能为空
   * @param int $pool_max_size 连接池最大连接数
   * @param int $pool_fill_size 连接池最小填充连接数，0 表示不预填充
   */
  public function __construct(
    string $host = '127.0.0.1',
    int $port = 6379,
    string $password = '',
    int $db_index = 0,
    float $timeout = 0,
    int $retry_interval = 1000,
    float $read_timeout = 0,
    protected string $prefix = '',
    protected string $tag_prefix = 'tag:',
    protected int $expire = 0,
    protected string $tag_store = 'TAG_STORE',
    int $pool_max_size = 10,
    int $pool_fill_size = 0
  ) {
    $this->pool = new RedisPool(
      new RedisConfig(
        host: $host,
        port: $port,
        password: $password,
        db_index: $db_index,
        timeout: $timeout,
        retry_interval: $retry_interval,
        read_timeout: $read_timeout,
        prefix: $prefix,
        tag_prefix: $tag_prefix,
        expire: $expire,
        tag_store: $tag_store,
        pool_max_size: $pool_max_size,
        pool_fill_size: $pool_fill_size
      )
    );
    parent::__construct(
      $prefix,
      $tag_prefix,
      $tag_store,
      $expire
    );
  }

  /**
   * 执行单条 Redis Lua 命令
   *
   * @inheritDoc
   */
  public function eval(string $script, array $arguments, int $keyCount): mixed
  {
    return $this->withConnection(static fn (\Redis $redis): mixed => $redis->eval($script, $arguments, $keyCount));
  }

  /**
   * @inheritDoc
   * @throws RedisException 无法到达 Redis 服务器
   */
  #[Override] public function inc(string $key, int $step = 1): false|int
  {
    $key = $this->getCacheKey($key);
    return $this->withConnection(fn (\Redis $redis) => $redis->incrBy($key, $step));
  }

  /**
   * 显式获取或复用当前上下文的 Redis 会话
   *
   * 显式会话保留至 close 或协程结束，供原生事务和流水线连续使用。
   * 普通命令经 withConnection 借用时，仅在调用期间占用新取得的连接。
   *
   * 非协程环境区分两种模式：
   * - CLI 进程（命令行脚本）：连接存入进程级上下文长期持有以复用，
   *   复用前 ping 检测存活并恢复会话状态（见 isAlive），失效关闭重建；
   * - server 模式非 worker 进程（master/manager 回调，如非协程化的
   *   managerStart）：短连接模式，不缓存连接，由 withConnection 在每条
   *   命令后即时归还（池在旁路模式下 put 即关闭），避免常驻进程长期占用。
   *
   * @return \Redis Redis 连接实例
   * @throws RedisException 连接失败时抛出
   */
  #[Override] public function connect(): \Redis
  {
    $context = Coroutine::getContext();
    if (isset($context[self::CONTEXT_CONNECTION_KEY])) {
      $redis = $context[self::CONTEXT_CONNECTION_KEY];
      // 协程环境：连接生命周期 = 协程生命周期（defer 自动归还），
      // 借出时池已做过健康检测，复用前不再 ping，避免每次操作多一次 RTT
      if (Coroutine::isCoroutine() || $redis->getMode() !== \Redis::ATOMIC) { return $redis; }
      // 非协程 CLI 的批处理也不能插入探活命令，否则会污染 EXEC 的回复序列。
      // 原子模式的显式连接可能被进程级上下文长期持有（无 defer 归还），
      // 复用前必须检测存活——Redis 重启/空闲踢线后旧连接已失效，
      // 直接复用会抛 RedisException。关闭失效连接并落入下方重建流程
      if ($this->isAlive($redis)) { return $redis; }
      try {
        $redis->close();
      } catch (RedisException) {
        // 连接已失效时 close 可能再抛异常，丢弃旧连接即可
      }
      unset($context[self::CONTEXT_CONNECTION_KEY]);
    }
    $redis = $this->pool->pop();
    // 短连接模式：连接不入上下文缓存，由 withConnection 在命令后即时归还
    if (!$this->isShortConnection()) {
      $context[self::CONTEXT_CONNECTION_KEY] = $redis;
    }
    if (Coroutine::isCoroutine()) {
      // 长驻协程可能执行大量短命令。每个驱动只登记一个退出回调，检查最近借出的连接是否仍归此协程持有。
      $cleanupKey = self::CONTEXT_CONNECTION_KEY . '.cleanup.' . spl_object_id($this);
      if (!isset($context[$cleanupKey])) {
        Coroutine::defer(function () use ($context, $cleanupKey): void {
          $this->releaseConnection($context[$cleanupKey]);
        });
      }
      $context[$cleanupKey] = $redis;
    }
    return $redis;
  }

  /**
   * 判定当前是否为短连接模式：server 模式下的非 worker 非协程回调
   *
   * managerStart 等 Swoole 事件在部分版本中未协程化，回调若使用 Cache，
   * 连接会因非协程无 defer 而滞留进程级上下文——常驻 manager 进程将
   * 长期占用一条 Redis 连接。此模式下改为每条命令独立借还。
   *
   * @return bool 短连接模式返回 true
   */
  private function isShortConnection(): bool
  {
    return !Coroutine::isCoroutine() && ProcessRole::isServerMode() && !ProcessRole::isWorker();
  }

  /**
   * 在当前显式会话或临时借出的连接上执行命令
   *
   * 调用前已经持有的连接可能在 MULTI、WATCH 或流水线中，由会话持有者负责归还。
   * 首次借出的连接只服务本次命令，避免后续数据库锁等待占用 Redis 池。
   *
   * @param callable(\Redis):mixed $fn 在已借出连接上执行的命令
   * @return mixed 命令执行结果
   * @throws \Throwable 连接获取或命令执行失败
   */
  private function withConnection(callable $fn): mixed
  {
    $hasSession = isset(Coroutine::getContext()[self::CONTEXT_CONNECTION_KEY]);
    $redis = $this->connect();
    try {
      return $fn($redis);
    } finally {
      if ($this->isShortConnection()) {
        $this->pool->put($redis);
      } elseif (!$hasSession) {
        $this->releaseConnection($redis);
      }
    }
  }

  /**
   * 检测 Redis 连接是否存活并恢复会话状态（仅非协程复用路径调用）
   *
   * 注意 phpredis 6.x 的特性：连接断开后，下一次命令会透明重建 TCP 连接，
   * 但 AUTH/SELECT 会话状态随旧连接一并丢失（密码场景报 NOAUTH、
   * db_index 场景静默落入 db 0）。因此 ping 通过后还需显式选择配置库：
   * 1. db_index !== 0 时执行幂等的 SELECT 恢复库状态；
   * 2. 密码场景下 phpredis 透明重连后 ping 本身即抛 NOAUTH，
   *    走 catch 判定失效，由调用方关闭重建（createConnection 重新认证）。
   *
   * @param \Redis $redis 待检测的连接实例
   * @return bool 连接可用返回 true
   */
  private function isAlive(\Redis $redis): bool
  {
    try {
      $result = $redis->ping();
      if ($result !== true && $result !== '+PONG') { return false; }
      // db_index 为 0 时无需恢复（phpredis 透明重连默认落在 db 0）
      if ($this->pool->getConfig()->db_index !== 0) {
        $redis->select($this->pool->getConfig()->db_index);
      }
      return true;
    } catch (RedisException) {
      return false;
    }
  }

  /**
   * 幂等归还连接：仅当上下文中仍是该连接时才归还
   *
   * close() 手动归还与 defer 自动归还并发触发时，后到者因上下文键
   * 已被清除而跳过，防止同一连接被重复 put 造成一连接多持有。
   *
   * @param \Redis $redis 待归还的连接实例
   */
  private function releaseConnection(\Redis $redis): void
  {
    $context = Coroutine::getContext();
    if (($context[self::CONTEXT_CONNECTION_KEY] ?? null) === $redis) {
      unset($context[self::CONTEXT_CONNECTION_KEY]);
      $this->pool->put($redis);
    }
  }

  /**
   * 读取当前协程的锁持有列表
   *
   * @return array<string,array{scene:string,secretKey:string,autoUnlock:bool}>
   */
  private function getLockList(): array
  {
    return Coroutine::getContext()[self::CONTEXT_LOCK_LIST_KEY] ?? [];
  }

  /**
   * 记录当前协程持有的锁
   *
   * @param string $lockId 锁ID
   * @param array{scene:string,secretKey:string,autoUnlock:bool} $lockInfo 锁信息
   */
  private function addLock(string $lockId, array $lockInfo): void
  {
    Coroutine::getContext()[self::CONTEXT_LOCK_LIST_KEY][$lockId] = $lockInfo;
  }

  /**
   * 移除当前协程已释放的锁记录
   *
   * @param string $lockId 锁ID
   */
  private function removeLock(string $lockId): void
  {
    $context = Coroutine::getContext();
    if (isset($context[self::CONTEXT_LOCK_LIST_KEY][$lockId])) {
      unset($context[self::CONTEXT_LOCK_LIST_KEY][$lockId]);
    }
  }

  /**
   * @inheritDoc
   * @throws RedisException 无法到达 Redis 服务器
   */
  #[Override] public function dec(string $key, int $step = 1): false|int
  {
    $key = $this->getCacheKey($key);
    return $this->withConnection(fn (\Redis $redis) => $redis->decrBy($key, $step));
  }

  /**
   * @inheritDoc
   * @throws RedisException 无法到达 Redis 服务器
   */
  #[Override] public function get(string $key, mixed $default = null): mixed
  {
    $key = $this->getCacheKey($key);
    $value = $this->withConnection(fn (\Redis $redis) => $redis->get($key));
    if (false === $value) { return $default; }
    return $this->unserialize($value);
  }

  /**
   * Redis 专用的反序列化：将数字字符串还原为原始数值类型
   *
   * Redis 将所有值存储为字符串，整数经 serialize 跳过后以数字字符串存入，
   * 反序列化时需识别数字字符串并还原为 int/float，其余走标准反序列化。
   *
   * @param mixed $data 从 Redis 取出的原始数据
   * @return mixed 还原后的原始值
   */
  #[Override] protected function unserialize(mixed $data): mixed
  {
    if (QueueRecord::isEncoded($data)) {
      return $this->unpackQueueRecord($data);
    }
    // Redis 的 get/set 操作：serialize 对整数直接返回（不序列化），Redis 将其存为字符串。
    // unserialize 时，从 Redis 取出的数据始终为字符串，需要判断是否为数字字符串
    // （对应 serialize 中跳过序列化的整数），如果是则转为数值类型，否则正常反序列化
    if (is_int($data) || is_float($data)) { return $data; }
    if (is_string($data) && is_numeric($data)) {
      // 数字字符串：对应 serialize 中跳过序列化的整数/浮点数
      // 判断是否为浮点数格式（含小数点或科学计数法）
      if (str_contains($data, '.') || stripos($data, 'e') !== false) {
        return (float)$data;
      }
      return (int)$data;
    }
    return parent::unserialize($data);
  }

  /**
   * @inheritDoc
   * @throws RedisException 无法到达 Redis 服务器
   */
  #[Override] public function delete(array|string $keys): false|int
  {
    if (is_string($keys)) { $keys = [$keys]; }
    foreach ($keys as $index => $key) {
      $keys[$index] = $this->getCacheKey($key);
    }
    return $this->withConnection(fn (\Redis $redis) => $redis->del(...$keys));
  }

  /**
   * @inheritDoc
   * @throws RedisException 无法到达 Redis 服务器
   */
  #[Override] public function has(string $key): bool
  {
    $key = $this->getCacheKey($key);
    return (bool)$this->withConnection(fn (\Redis $redis) => $redis->exists($key));
  }

  /**
   * @inheritDoc
   * @throws RedisException 无法到达 Redis 服务器
   */
  #[Override] public function clear(): bool
  {
    return (bool)$this->withConnection(fn (\Redis $redis) => $redis->flushDB());
  }

  /**
   * @inheritDoc
   * @throws RedisException
   */
  #[Override] public function lock(
    string $scene,
    int $expire = 10,
    bool $autoUnlock = false,
    int $retry = 5,
    float|int $sleep = 0.2
  ): string {
    if ($retry <= 0) { $retry = 1; }
    $result = false;
    $key = $this->getLockKey($scene);
    $lockId = md5(uniqid("{$key}_", true) . '_' . Coroutine::getCid());
    while ($retry-- > 0) {
      // 设置锁/取锁
      $result = $this->withConnection(
        fn (\Redis $redis) => $redis->set($key, $lockId, ['NX', 'EX' => $expire])
      );
      if ($result) {
        // 加入到当前协程的锁列表中
        $this->addLock($lockId, [
          'scene' => $scene,
          'secretKey' => $lockId,
          'autoUnlock' => $autoUnlock
        ]);
        // 取锁成功跳出循环
        break;
      }
      // 未获得锁，休眠重试
      System::sleep($sleep);
    }
    if ($result === false) { throw new CacheErrorException('数据系统繁忙，请稍后重试'); }
    return $lockId;
  }

  /**
   * @inheritDoc
   * @throws RedisException 无法到达 Redis 服务器
   */
  #[Override] public function set(
    string $key,
    mixed $value,
    DateTime|int|null $expire = null,
    bool $NX = false
  ): bool {
    if (is_null($expire)) { $expire = $this->expire; }
    $key = $this->getCacheKey($key);
    $expire = $this->formatExpireTime($expire);
    $value = $this->serialize($value);
    $options = [];
    if ($NX) { $options[] = 'NX'; }
    if ($expire > 0) { $options['EX'] = $expire; }
    return $this->withConnection(fn (\Redis $redis) => $redis->set($key, $value, $options));
  }

  /**
   * Redis 专用的序列化：整数跳过序列化直接存储，由 Redis 原生管理数值类型
   *
   * @param mixed $data 待序列化的缓存数据
   * @return mixed 序列化后的字符串或原始整数
   */
  #[Override] protected function serialize(mixed $data): mixed
  {
    // 如果是整数则直接返回
    if (is_int($data)) { return $data; }
    return parent::serialize($data);
  }

  /**
   * @inheritDoc
   * @throws RedisException
   */
  #[Override] public function ttl(string $key): false|int
  {
    $key = $this->getCacheKey($key);
    $result = $this->withConnection(fn (\Redis $redis) => $redis->ttl($key));
    if ($result === -2 || $result === false) { return false; }
    return $result;
  }

  /**
   * @inheritDoc
   */
  #[Override] public function close(): void
  {
    // 释放当前协程 autoUnlock 的锁（须在归还连接前执行，unlock 依赖连接）
    foreach ($this->getLockList() as $lockId => $lockInfo) {
      if ($lockInfo['autoUnlock']) {
        try {
          $this->unlock($lockId);
        } catch (RedisException) {
        }
      }
    }
    $redis = Coroutine::getContext()[self::CONTEXT_CONNECTION_KEY] ?? null;
    if ($redis instanceof \Redis) {
      $this->releaseConnection($redis);
    }
  }

  /**
   * @inheritDoc
   * @throws RedisException
   */
  #[Override] public function unlock(string $id): bool
  {
    $lockList = $this->getLockList();
    if (!isset($lockList[$id])) { return false; }
    $lockInfo = $lockList[$id];
    $scene = $this->getLockKey($lockInfo['scene']);
    $script = <<<LUA
                local key=KEYS[1]
                local value=ARGV[1]
                if(redis.call('get', key) == value)
                then
                return redis.call('del', key)
                end
                LUA;
    $value = $lockInfo['secretKey'];
    $result = $this->withConnection(fn (\Redis $redis) => $redis->eval($script, [$scene, $value], 1));
    if ($result) { $this->removeLock($id); }
    return (bool)$result;
  }

  /**
   * @inheritDoc
   */
  #[Override] public function sAddArray(string $key, array|string $values): false|int
  {
    $key = $this->getCacheKey($key);
    if (is_string($values)) { $values = [$values]; }
    // 修复：sAddArray 必须对所有值使用 parent::serialize() 进行完整序列化，
    // 因为 Redis Set 存储的是字符串，$this->serialize 对整数会跳过序列化直接返回 int，
    // 但 Redis sAdd 会将 int 转为字符串，后续 unserialize 无法正确反序列化原始字符串
    $values = array_map('serialize', $values);
    return $this->withConnection(fn (\Redis $redis) => $redis->sAdd($key, ...$values));
  }

  /**
   * @inheritDoc
   * @throws RedisException 无法到达 Redis 服务器
   */
  #[Override] public function getArray(string $key): array|false
  {
    $name = $this->getCacheKey($key);
    $result = $this->withConnection(fn (\Redis $redis) => $redis->sMembers($name));
    if ($result === false) { return false; }
    // 修复：与 sAddArray 保持一致，使用 unserialize() 而非 $this->unserialize()
    // 因为 sAddArray 使用 serialize() 存入，getArray 必须使用 unserialize() 取出
    return array_map('unserialize', $result);
  }

  /**
   * @inheritDoc
   */
  #[Override] public function sRemoveArray(string $key, array|string $values): false|int
  {
    if (is_string($values)) { $values = [$values]; }
    // 修复：与 sAddArray 保持一致，使用 serialize() 而非 $this->serialize()
    $values = array_map('serialize', $values);
    $name = $this->getCacheKey($key);
    return $this->withConnection(fn (\Redis $redis) => $redis->sRem($name, ...$values));
  }
}
