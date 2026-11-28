<?php

/* 职责：装配原生服务、生命周期钩子与 Worker 监督；业务执行由事件和任务模块负责。 */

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

namespace Viswoole\Core;

use Closure;
use Exception;
use Socket;
use Swoole\Constant;
use Swoole\Process;
use Swoole\Server as SwooleServer;
use Swoole\Server\Port;
use Viswoole\Core\Exception\Handle;
use Viswoole\Core\Exception\ServerException;
use Viswoole\Core\Exception\ServerNotFoundException;
use Viswoole\Core\Server\ProcessRole;
use Viswoole\Core\Server\Worker\WorkerSupervisor;
use Viswoole\Core\Server\ServerEventHook;
use Viswoole\Core\Server\Shutdown\ShutdownPolicy;
use Viswoole\Core\Server\Shutdown\ShutdownRuntime;

/**
 * Swoole 服务器代理类
 *
 * 封装 Swoole\Server 的创建、配置和启动流程，通过 __call 魔术方法代理原始 Swoole 方法调用。
 * 支持多服务器配置、事件钩子、进程守护和 PID 文件管理。
 *
 * @link https://wiki.swoole.com/zh-cn/#/server/methods
 *
 * @method Port|false listen(string $host, int $port, int $sock_type)
 * @method Port|false addlistener(string $host, int $port, int $sock_type)
 * @method bool on(string $event_name, callable $callback)
 * @method Closure|array|string|null getCallback(string $event_name)
 * @method bool set(array $settings)
 * @method bool send(string|int $fd, string $send_data, int $serverSocket = -1)
 * @method bool sendto(string $ip, int $port, string $send_data, int $server_socket = -1)
 * @method bool sendwait(int $conn_fd, string $send_data)
 * @method bool exists(int $fd)
 * @method bool exist(int $fd)
 * @method bool protect(int $fd, bool $is_protected = true)
 * @method bool sendfile(int $conn_fd, string $filename, int $offset = 0, int $length = 0)
 * @method bool close(int $fd, bool $reset = false)
 * @method bool confirm(int $fd)
 * @method bool pause(int $fd)
 * @method bool resume(int $fd)
 * @method int|false task(mixed $data, int $taskWorkerIndex = -1, ?callable $finishCallback = null)
 * @method mixed taskwait(mixed $data, float $timeout = 0.5, int $taskWorkerIndex = -1)
 * @method array|false taskWaitMulti(array $tasks, float $timeout = 0.5)
 * @method array|false taskCo(array $tasks, float $timeout = 0.5)
 * @method bool finish(mixed $data)
 * @method bool reload(bool $only_reload_taskworker = false)
 * @method bool shutdown()
 * @method bool stop(int $workerId = -1, bool $waitEvent = false)
 * @method int getLastError()
 * @method array|false heartbeat(bool $ifCloseConnection = true)
 * @method array|false getClientInfo(int $fd, int $reactor_id = -1, bool $ignoreError = false)
 * @method array|false getClientList(int $start_fd = 0, int $find_count = 10)
 * @method int|false getWorkerId()
 * @method int|false getWorkerPid(int $worker_id = -1)
 * @method int|false getWorkerStatus(int $worker_id = -1)
 * @method int getManagerPid()
 * @method int getMasterPid()
 * @method array|false connection_info(int $fd, int $reactor_id = -1, bool $ignoreError = false)
 * @method array|false connection_list(int $start_fd = 0, int $find_count = 10)
 * @method bool sendMessage(mixed $message, int $dst_worker_id)
 * @method array|string|false command(string $name, int $process_id, int $process_type, mixed $data, bool $json_decode = true)
 * @method bool addCommand(string $name, int $accepted_process_types, callable $callback)
 * @method int addProcess(Process $process)
 * @method array stats()
 * @method Socket|false getSocket(int $port = 0)
 * @method bool bind(int $fd, int $uid)
 *
 * @see SwooleServer
 */
class Server
{
  /**
   * @var string 默认异常处理类
   */
  public const string DEFAULT_EXCEPTION_HANDLE = Handle::class;
  /**
   * @var array Swoole\Server 构造参数默认值（host/port/mode/sock_type）
   */
  public const array DEFAULT_CONSTRUCT_ARGUMENTS = [
    //指定监听的 ip 地址。
    'host' => '0.0.0.0',
    //指定监听的端口
    'port' => 9501,
    //运行模式
    'mode' => SWOOLE_PROCESS,
    // Server 的类型
    'sock_type' => SWOOLE_SOCK_TCP,
  ];
  // 修复#8: 类常量依赖BASE_PATH存在加载顺序风险，改为静态方法延迟计算
  /**
   * @var string 当前服务名称
   */
  public readonly string $serverName;
  /**
   * @var array 合并后的服务配置（construct/options/events/exception_handle/type）
   */
  protected array $config;
  /**
   * @var bool 服务是否已启动，防止重复启动
   */
  private bool $isStart = false;
  /**
   * @var SwooleServer Swoole 原始服务实例
   */
  private SwooleServer $server;

  /**
   * @param string $server_name 服务名称，对应 config/server.php 中的键名
   * @param Event $event 事件管理器实例
   * @throws ServerNotFoundException 服务配置不存在时抛出
   */
  public function __construct(string $server_name, protected Event $event)
  {
    bind(self::class, $this);
    $server_name = strtolower($server_name);
    /**
     * 当前正在运行的服务名称
     */
    // 修复#9: define()重复构造报Warning，增加defined检查
    if (!defined('SERVER_NAME')) {
      define('SERVER_NAME', $server_name);
    }
    $this->serverName = $server_name;
    $this->event->emit(FrameworkEvent::ServerCreating, [$this]);
    $this->getConfig();
    $this->server = $this->createSwooleServer();
    bind(SwooleServer::class, $this->server);
    $this->event->emit(FrameworkEvent::ServerCreated, [$this]);
  }

  /**
   * 加载并合并服务配置，包括构造参数、全局选项、事件钩子和 PID 文件路径
   *
   * @return array{construct:array,options:array,events:array,exception_handle:string,type:string} 完整服务配置
   * @throws ServerNotFoundException 服务未定义或 type 配置错误时抛出
   * @throws Exception PID 目录创建失败时抛出
   */
  public function getConfig(): array
  {
    if (isset($this->config)) { return $this->config; }
    $config = $this->loadDefinition();
    // 判断异常处理方法
    if (!isset($config['exception_handle'])) { $config['exception_handle'] = self::DEFAULT_EXCEPTION_HANDLE; }

    // 服务构造参数
    $config['construct'] = array_merge(
      self::DEFAULT_CONSTRUCT_ARGUMENTS,
      $config['construct'] ?? []
    );
    // 全局配置
    $globalOptions = config('server.options', self::getDefaultGlobalOption());
    // 合并配置
    $config['options'] = ShutdownPolicy::normalizeOptions(
      array_merge($globalOptions, $config['options'] ?? [])
    );
    // 添加事件
    ServerEventHook::addEvents(
      array_merge(config('server.events', []), $config['events'] ?? [])
    );
    // HOOK事件监听
    $config['events'] = ServerEventHook::getEventHooks();
    // 任务回调协程化
    $config['options'][Constant::OPTION_TASK_ENABLE_COROUTINE] = true;
    $config['options'] = $this->preparePidOptions($config['options']);
    $this->config = $config;
    return $config;
  }

  /**
   * 加载服务定义并校验类型，不负责事件或进程资源初始化
   *
   * @return array 已校验类型的服务定义
   * @throws ServerNotFoundException 服务未定义或 type 配置错误时抛出
   */
  private function loadDefinition(): array
  {
    $config = config("server.servers.$this->serverName");
    if (empty($config)) {
      throw new ServerNotFoundException(
        "{$this->serverName}服务未定义，请检查" . BASE_PATH . '/config/server.php配置文件。'
      );
    }
    // 修复: instanceof 优先级高于 ??，且 instanceof 无法用于字符串变量，改用 is_subclass_of
    $type = $config['type'] ?? null;
    if (!is_string($type) || !is_subclass_of($type, SwooleServer::class)) {
      throw new ServerNotFoundException(
        "{$this->serverName}服务type属性配置错误，请检查" . BASE_PATH . '/config/server.php配置文件。'
      );
    }
    return $config;
  }

  /**
   * 获取 Swoole 全局默认配置项
   *
   * @return array Swoole Server 全局选项默认值
   */
  public static function getDefaultGlobalOption(): array
  {
    return [
      // 一键协程化Hook函数范围 参考https://wiki.swoole.com/#/server/setting?id=hook_flags
      Constant::OPTION_HOOK_FLAGS => SWOOLE_HOOK_ALL,
      // 是否启用异步风格服务器的协程支持
      Constant::OPTION_ENABLE_COROUTINE => true,
      // 协程任务退出时等待已有任务，窗口统一由停机策略协调
      Constant::OPTION_RELOAD_ASYNC => true,
      Constant::OPTION_MAX_WAIT_TIME => ShutdownPolicy::DEFAULT_GRACE_SECONDS,
      // 最大协程数
      Constant::OPTION_MAX_CONCURRENCY => 10000,
      // 进程守护运行
      Constant::OPTION_DAEMONIZE => false,
      // 进程守护运行默认输出日志路径
      Constant::OPTION_LOG_FILE => BASE_PATH . '/runtime/swoole.log',
      // 最大请求数 0为不限制
      Constant::OPTION_MAX_REQUEST => 100000,
      // 客户端连接的缓存区长度
      Constant::OPTION_SOCKET_BUFFER_SIZE => 2 * 1024 * 1024,
      // 发送输出缓冲区内存尺寸
      Constant::OPTION_BUFFER_OUTPUT_SIZE => 2 * 1024 * 1024,
      // 数据包最大尺寸 最小64k
      Constant::OPTION_PACKAGE_MAX_LENGTH => 2 * 1024 * 1024,
      // 日志输出等级
      Constant::OPTION_LOG_LEVEL => SWOOLE_LOG_WARNING
    ];
  }

  /**
   * 补充默认 PID 文件路径并确保其目录存在
   *
   * @param array $options 合并后的原生选项
   * @return array 已准备 PID 路径的选项
   * @throws Exception PID 目录创建失败时抛出
   */
  private function preparePidOptions(array $options): array
  {
    // 判断PID存储路径是否设置
    if (empty($options[Constant::OPTION_PID_FILE])) {
      $options[Constant::OPTION_PID_FILE] = self::getDefaultPidStoreDir() . "/$this->serverName.pid";
    }
    // 判断PID存储路径是否存在，如果不存在则创建
    $pid_file = $options[Constant::OPTION_PID_FILE];
    // 获取目录路径
    $directory = dirname($pid_file);
    // 检查目录是否存在，如果不存在则创建它
    if (!is_dir($directory) && !mkdir($directory, 0755, true)) {
      throw new Exception("无法创建PID目录: $directory");
    }
    return $options;
  }

  /**
   * 获取 PID 文件默认存储目录
   *
   * @return string PID 目录绝对路径
   */
  public static function getDefaultPidStoreDir(): string
  {
    return BASE_PATH . '/runtime/server_pid';
  }

  /**
   * 根据配置创建 Swoole\Server 实例，设置选项并注册事件监听
   *
   * @return SwooleServer 已初始化的 Swoole 服务实例
   */
  protected function createSwooleServer(): SwooleServer
  {
    /**
     * @var SwooleServer $server
     */
    $server = new $this->config['type'](...$this->config['construct']);
    $events = $this->config['events'] ?? [];
    // 设置配置
    $server->set($this->config['options']);
    ShutdownRuntime::prepare();
    WorkerSupervisor::prepare($server, $this->config['worker_supervisor'] ?? []);
    // 注册监听事件
    foreach ($events as $event_name => $handler) {
      $server->on($event_name, $handler);
    }
    return $server;
  }

  /**
   * 判断服务是否已启动
   *
   * @return bool 已启动返回 true
   */
  public function isStart(): bool
  {
    return $this->isStart;
  }

  /**
   * 获取服务名称
   *
   * @return string 服务名称
   */
  public function getName(): string
  {
    return $this->serverName;
  }

  /**
   * 启动 Swoole 服务，支持进程守护模式
   *
   * @param bool $daemonize 是否以守护进程方式运行
   * @throws ServerException 服务已在运行或启动失败时抛出
   */
  public function start(bool $daemonize = false): void
  {
    $serverName = $this->serverName;
    if ($this->isStart) { throw new ServerException("{$serverName}服务已在运行中，请勿重复启动服务。"); }
    $this->isStart = true;
    // 在触发启动事件前标记 master 角色：ServerStarting 监听器已处于服务启动
    // 流程内，其 Db/Cache 调用应遵循非 worker 进程短连接语义，而非 CLI 池行为
    ProcessRole::markAsMaster();
    // 触发ServerStarting事件
    $this->event->emit(FrameworkEvent::ServerStarting, [$this]);
    // 进程守护
    if ($daemonize) { $this->server->set([Constant::OPTION_DAEMONIZE => $daemonize]); }
    $result = $this->server->start();
    $this->isStart = false;
    if (!$result) { throw new ServerException("{$serverName}服务启动失败"); }
  }

  /**
   * 将未定义方法调用代理到 Swoole\Server 原始实例
   *
   * @param string $name 方法名
   * @param array $arguments 方法参数
   * @return mixed Swoole\Server 方法返回值
   */
  public function __call(string $name, array $arguments)
  {
    return call_user_func_array([$this->getServer(), $name], $arguments);
  }

  /**
   * 获取 Swoole\Server 原始实例，必须在服务创建完成后调用
   *
   * @return SwooleServer Swoole 原始服务实例
   */
  public function getServer(): SwooleServer
  {
    return $this->server;
  }
}
