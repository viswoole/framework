<?php

declare(strict_types=1);

/* 职责：启动真实 Swoole 节点并驱动生产 TaskManager；只隔离应用路由、配置和日志装配。 */

namespace Viswoole\Core\Facade {
  /**
   * 测试节点的原生服务定位
   */
  final class Server
  {
    /**
     * @var \Swoole\Server 当前节点服务
     */
    public static \Swoole\Server $instance;
    /**
     * 获取本机原生服务
     * @return \Swoole\Server 真实服务
     */
    public static function getServer(): \Swoole\Server { return self::$instance; }
    /**
     * 获取本机 Worker 身份
     * @return int 当前进程身份
     */
    public static function getWorkerId(): int { return self::$instance->worker_id; }
  }
}

namespace Viswoole\Log\Facade {
  /**
   * 将场景日志写 stderr，不加载业务应用
   */
  final class Log
  {
    /**
     * 输出队列日志
     * @param string $message 消息
     * @param array $context 非业务载荷上下文
     * @return void 已输出
     */
    public static function task(string $message, array $context = []): void { error_log($message); }
  }
}

namespace {
  require dirname(__DIR__, 3) . '/vendor/autoload.php';
  require __DIR__ . '/bootstrap.php';
  require_once __DIR__ . '/../Support/TaskDispatchTraceServer.php';

  use Viswoole\Tests\TaskQueue\Support\TaskDispatchTraceServer;
  use Viswoole\Cache\CacheManager;
  use Viswoole\Cache\Contract\CacheDriverInterface;
  use Viswoole\Core\App;
  use Viswoole\Core\Config;
  use Viswoole\Core\Facade\Server;
  use Viswoole\Core\Server\ProcessRole;
  use Viswoole\Core\Server\ServerEventHook;
  use Viswoole\Core\Server\Shutdown\ShutdownRuntime;
  use Viswoole\Core\Server\Task\TaskManager;
  use Viswoole\Core\Server\Task\TaskProxy;
  use Viswoole\Core\Server\Task\TaskQueueRecoveryTimer;

  /**
   * 容量消息经正式 invoke 与容器分发，原生服务由本测试节点持有。
   */
  final class ClusterNodeApplication extends App
  {
    /**
     * 绑定节点实际启动的服务
     *
     * 队列场景自行装配 TaskManager，避免加载框架示例配置中的其他提供者。
     *
     * @return void 事件参数可由当前节点容器解析
     */
    protected function initialize(): void
    {
      $this->bind(\Swoole\Server::class, static fn (): \Swoole\Server => Server::getServer());
    }
  }

  /**
   * 子进程按需创建 Redis 连接，禁止 fork 复用父连接
   */
  final class ClusterNodeCache extends CacheManager
  {
    /**
     * @var QueueTestRedis|null 当前进程独立商店
     */
    private ?QueueTestRedis $driver = null;
    /**
     * 保存隔离前缀
     * @param string $prefix 本轮节点共享的测试前缀
     */
    public function __construct(private readonly string $prefix) {}
    /**
     * 获取本进程商店
     * @param string|null $name 商店名
     * @return CacheDriverInterface 真实 Redis 驱动
     */
    public function store(?string $name = null): CacheDriverInterface { return $this->driver ??= new QueueTestRedis($this->prefix); }
  }

  /**
   * 仅提供当前节点基础设施配置
   */
  final class ClusterNodeConfig extends Config
  {
    /**
     * 保存节点身份
     * @param string $node 当前节点名称
     * @param int $capacity 每个任务进程的协程预算
     */
    public function __construct(private readonly string $node, private readonly int $capacity) {}
    /**
     * 获取测试配置
     * @param string|null $name 配置键
     * @param mixed $default 默认值
     * @return mixed 配置值
     */
    public function get(?string $name = null, mixed $default = null): mixed
    {
      return match ($name) {
        'task.instance_id' => $this->node,
        'task.lease_seconds' => 2,
        'task.concurrency_per_worker' => $this->capacity,
        'task.retry' => ['max_attempts' => 3, 'base_seconds' => 1, 'max_seconds' => 1],
        default => $default,
      };
    }
  }

  $spec = json_decode(file_get_contents(getenv('QUEUE_CLUSTER_NODE_SPEC')), true, flags: JSON_THROW_ON_ERROR);
  $node = $spec['node'];
  $prefix = $spec['prefix'];
  $cache = new ClusterNodeCache($prefix);
  $manager = new TaskManager($cache, new ClusterNodeConfig($node, $spec['trace'] === null ? 1 : 8));
  // 协程 Task Worker 使用原生 finish 显式回传同步结果，验证本机路由而非原生自动返回差异。
  $manager->register('where', static function (TaskProxy $task) use ($node): void { $task->finish($node); });
  $manager->register('work', static function (TaskProxy $task) use ($cache, $node, $prefix): bool {
    $redis = $cache->store()->connect();
    $id = $task->queue_id;
    $server = Server::getServer();
    if ($server instanceof TaskDispatchTraceServer) { $server->beginTask($id); }
    $running = $redis->hIncrBy($prefix . 'running', $node, 1);
    $redis->hSet($prefix . 'max', $node, max($running, (int)$redis->hGet($prefix . 'max', $node)));
    $redis->hSet($prefix . 'started', $id, $node);
    $record = $cache->store()->getQueueMetadata($id);
    if (($task->data['block'] ?? false) && $record['attempts'] === 1) { while (true) {} }
    if (($task->data['hang'] ?? false) && $record['attempts'] === 1) {
      while (true) { Swoole\Coroutine::sleep(0.05); }
    }
    try {
      Swoole\Coroutine::sleep((float)$task->data['duration']);
      $record = $cache->store()->getQueueMetadata($id);
      $redis->hIncrBy($prefix . 'completions', $id, 1);
      $redis->hSet($prefix . 'results', $id, json_encode([
        'node' => $node, 'queueId' => $id, 'producer' => $record['producerInstanceId'], 'attempts' => $record['attempts'],
      ], JSON_THROW_ON_ERROR));
      return true;
    } finally {
      if ($server instanceof TaskDispatchTraceServer) { $server->record('finish', $id); }
      $redis->hIncrBy($prefix . 'running', $node, -1);
    }
  });
  $hooks = (new ReflectionProperty(ServerEventHook::class, 'handles'))->getValue();
  $workerStart = end($hooks['workerstart']);
  $onTask = end($hooks['task']);
  $onPipeMessage = ServerEventHook::getEventHooks()['pipemessage'];
  $server = $spec['trace'] === null
    ? new Swoole\Http\Server('127.0.0.1', $spec['port'], SWOOLE_PROCESS)
    : new TaskDispatchTraceServer($spec['port'], $spec['trace']);
  $server->set(['worker_num' => 1, 'task_worker_num' => $spec['trace'] === null ? 1 : 5, 'task_enable_coroutine' => true,
    'reload_async' => true, 'max_wait_time' => 3, 'log_file' => $spec['log']]);
  Server::$instance = $server;
  ClusterNodeApplication::factory();
  ShutdownRuntime::prepare();
  \Viswoole\Core\Server\Worker\WorkerSupervisor::prepare($server, ['heartbeat_seconds' => 1, 'task_seconds' => 2]);
  $stop = static function (): void {
    (new ReflectionProperty(ShutdownRuntime::class, 'isStopping'))->getValue()->set(1);
    TaskQueueRecoveryTimer::stop();
  };
  $server->on('WorkerStart', static function (Swoole\Server $server, int $id) use ($workerStart): void {
    ProcessRole::markAsWorker();
    ShutdownRuntime::workerStarted($server, $id);
    $workerStart($server, $id);
  });
  $server->on('Task', static fn (Swoole\Server $server, Swoole\Server\Task $task): mixed =>
    ShutdownRuntime::runTask($onTask, [$server, $task]));
  $server->on('PipeMessage', $onPipeMessage);
  $server->on('Finish', static function (): void {});
  $server->on('BeforeShutdown', $stop);
  $server->on('WorkerExit', static function (): void {
    TaskQueueRecoveryTimer::stop();
    ShutdownRuntime::workerExited();
  });
  $server->on('WorkerError', static function (
    $server,
    int $id,
    int $pid,
  ): void {
    \Viswoole\Core\Server\Worker\WorkerActivity::failed($pid);
  });
  $server->on('Request', static function ($request, $response) use ($manager, $server, $stop, $node): void {
    $result = ['node' => $node, 'pid' => getmypid(), 'taskPid' => $server->getWorkerPid(1)];
    if ($request->server['request_uri'] === '/kill-task') { posix_kill($server->getWorkerPid(1), SIGKILL); }
    if ($request->server['request_uri'] === '/kill-http') { Swoole\Timer::after(20, static fn () => posix_kill(getmypid(), SIGKILL)); }
    if ($request->server['request_uri'] === '/enqueue') {
      $result['ids'] = [];
      for ($index = 0; $index < (int)($request->get['count'] ?? 1); $index++) {
        $result['ids'][] = $manager->emit('work', ['duration' => (float)($request->get['duration'] ?? 0.1), 'hang' => ($request->get['hang'] ?? '') === '1', 'block' => ($request->get['block'] ?? '') === '1']);
      }
      if (($request->get['wakeOnly'] ?? '') === '1') {
        // 只关闭周期节拍，保留一次性容量唤醒；首条由测试显式领取，后续必须依赖真实IPC。
        foreach ((new ReflectionProperty(TaskQueueRecoveryTimer::class, 'timerIds'))->getValue() as $timerId) {
          if (Swoole\Timer::exists($timerId)) { Swoole\Timer::clear($timerId); }
        }
        (new ReflectionProperty(TaskManager::class, 'nextQueueScanAt'))->setValue($manager, 0);
        (new ReflectionMethod(TaskManager::class, 'recoverTasks'))->invoke($manager, $server);
      }
    }
    if ($request->server['request_uri'] === '/sync') { $result['result'] = $manager->emitWait('where', [], 1); }
    if ($request->server['request_uri'] === '/stop') {
      $stop();
      Swoole\Timer::after(20, static fn (): bool => $server->shutdown());
    }
    $response->end(json_encode($result, JSON_THROW_ON_ERROR));
  });
  $server->start();
}
