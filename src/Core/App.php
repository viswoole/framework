<?php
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

use RuntimeException;
use Swoole\Coroutine\Channel;
use Swoole\Table;
use Throwable;
use Viswoole\Cache\CacheManager;
use Viswoole\Cache\CacheService;
use Viswoole\Core\Service\MiddlewareService;
use Viswoole\Core\Service\Provider;
use Viswoole\Database\DbService;
use Viswoole\HttpServer\Contract\RequestInterface;
use Viswoole\HttpServer\Contract\ResponseInterface;
use Viswoole\HttpServer\HttpService;
use Viswoole\Log\LogManager;
use Viswoole\Log\LogService;
use Viswoole\Monitor\MonitorService;
use Viswoole\Router\Router;
use Viswoole\Router\RouterService;

/**
 * 应用容器
 *
 * 框架全局唯一的容器实例，负责服务注册、初始化与生命周期管理。
 *
 * @property Env $env 环境变量管理实例
 * @property Config $config 配置管理实例
 * @property Console $console 控制台管理实例
 * @property LogManager $log 日志控制器
 * @property Event $event 事件管理器
 * @property Server $server 应用控制器
 * @property CacheManager $cache 缓存管理器
 * @property Middleware $middleware 中间件管理器
 * @property Router $router 路由管理器
 * @property ResponseInterface $response HTTP响应对象
 * @property RequestInterface $request HTTP请求对象
 */
class App extends Container
{
  /**
   * 框架版本号
   */
  public const string VERSION = '1.13.7';
  /**
   * @var App|null 当前应用容器实例（单例）
   */
  protected static ?self $instance = null;
  /**
   * @var array<string,string|Closure> 接口标识映射
   */
  protected array $bindings = [
    'app' => App::class,
    'env' => Env::class,
    'config' => Config::class,
    'console' => Console::class,
    'event' => Event::class,
    'server' => Server::class
  ];
  /**
   * @var string[] 服务列表
   */
  protected array $services = [
    LogService::class,
    MonitorService::class,
    CacheService::class,
    MiddlewareService::class,
    RouterService::class,
    HttpService::class,
    DbService::class
  ];
  /**
   * @var Table 基于 Swoole 共享内存的配置表，用于跨 Worker 进程同步 debug 状态
   */
  private Table $_config;
  /**
   * @var float 应用启动时间戳（含微秒精度）
   */
  private float $startRunTime;
  /**
   * @var int|null 执行应用启动的协程标识，null 表示启动阶段已结束
   */
  private ?int $bootstrapCoroutineId = null;
  /**
   * @var Channel|null 启动完成时关闭并广播给并发调用者的通道
   */
  private ?Channel $bootstrapCompletion = null;
  /**
   * @var Throwable|null 等待者应收到的本次启动异常
   */
  private ?Throwable $bootstrapFailure = null;

  /**
   * 初始化进程级应用及其服务
   *
   * @throws Throwable 配置、服务提供者或启动事件执行失败
   */
  protected function __construct()
  {
    // 确保项目根路径已定义
    $this->getRootPath();
    $this->startRunTime = microtime(true);
    // 兼容swoole原生服务对象注入
    $this->bindings[\Swoole\Server::class] = function () {
      return $this->server->getServer();
    };
    $this->_config = new Table(1);
    $this->_config->column('debug', Table::TYPE_INT, 4);
    $this->_config->create();
    self::$instance = $this;
    $this->bootstrapCoroutineId = Coroutine::getCid();
    try {
      $this->bind(App::class, $this);
      $this->initialize();
      $this->event->emit(FrameworkEvent::AppInitialized);
    } catch (Throwable $failure) {
      $this->bootstrapFailure = $failure;
      self::$instance = null;
      throw $failure;
    } finally {
      $this->bootstrapCoroutineId = null;
      // 先发布最终状态，再唤醒等待者，因为关闭通道可能立即切回其他协程。
      $completion = $this->bootstrapCompletion;
      $this->bootstrapCompletion = null;
      $completion?->close();
    }
  }

  /**
   * 应用启动产生的依赖由进程持有，请求期间按容器的协程作用域缓存
   *
   * @param string $class 类名或绑定标识
   * @param object $instance 单例实例
   * @return void 单例已写入对应作用域
   */
  protected function setSingleInstance(string $class, object $instance): void
  {
    // 仅启动协程的解析结果归应用所有，避免把其他协程的实例写入进程池。
    if ($this->bootstrapCoroutineId === Coroutine::getCid()) {
      $this->instances[$class] = $instance;
      return;
    }
    parent::setSingleInstance($class, $instance);
  }

  /**
   * 获取项目根路径，首次调用时定义 BASE_PATH 常量
   *
   * @return string 项目根目录绝对路径（不含末尾分隔符）
   */
  public function getRootPath(): string
  {
    if (!defined('BASE_PATH')) {
      $dir = realpath(__DIR__);
      // src/Core 向上 2 级是框架根目录
      $frameworkRoot = dirname($dir, 2);
      // 作为依赖包安装时结构为 app/vendor/组织名/包名，框架根目录向上 2 级为 vendor 目录；
      // 框架自身开发时框架根目录即应用根目录
      $appRoot = basename(dirname($frameworkRoot, 2)) === 'vendor'
        ? dirname($frameworkRoot, 3)
        : $frameworkRoot;
      define('BASE_PATH', $appRoot);
    }
    return rtrim(BASE_PATH, DIRECTORY_SEPARATOR);
  }

  /**
   * 初始化应用：设置 debug 模式、时区，并注册所有服务提供者
   */
  protected function initialize(): void
  {
    // 初始化配置
    $this->setDebug($this->config->get('app.debug', false));
    // 系统默认时区
    date_default_timezone_set(
      $this->config->get('app.default_timezone', 'Asia/Shanghai')
    );
    // 注册服务
    $this->loadService();
  }

  /**
   * 设置 debug 模式，通过 Swoole\Table 写入共享内存以影响所有 Worker 进程
   *
   * @param bool $debug 是否开启调试模式
   */
  public function setDebug(bool $debug): void
  {
    $this->_config->set('config', ['debug' => $debug ? 1 : 0]);
  }

  /**
   * 加载并启动所有服务提供者，合并框架默认、用户配置和依赖包三处注册的服务
   */
  protected function loadService(): void
  {
    $services = $this->config->get('app.services', []);
    $depPath = $this->getVendorPath() . '/services.php';
    // 依赖包注册的服务
    $dependentServices = is_file($depPath) ? require $depPath : [];
    // 合并服务
    $this->services = array_merge($this->services, $services, $dependentServices);
    /**
     * @var Provider $service
     */
    $instances = [];
    // 遍历注册服务
    foreach ($this->services as $service) {
      /**
       * @var Provider $instance 反射得到的服务提供者实例
       */
      $instance = $this->invokeClass($service);
      if (property_exists($instance, 'bindings')) {
        $this->bindings = array_merge($this->bindings, $instance->bindings);
      }
      $instance->register();
      $instances[] = $instance;
    }
    // 启动服务
    foreach ($instances as $instance) $instance->boot();
    unset($instances);
  }

  /**
   * 获取 Composer 依赖包目录路径
   *
   * @return string vendor 目录绝对路径
   */
  public function getVendorPath(): string
  {
    return $this->getRootPath() . DIRECTORY_SEPARATOR . 'vendor';
  }

  /**
   * 获取应用容器单例，首次调用时自动创建
   *
   * 初始化期间仅启动协程可重入，其他协程等待注册及启动事件全部执行完成。
   *
   * @return App 应用容器实例
   * @throws Throwable 应用启动失败或当前调用无法等待启动完成
   */
  public static function factory(): App
  {
    if (!isset(self::$instance)) {
      return new static();
    }
    $app = self::$instance;
    if ($app->bootstrapCoroutineId !== null) {
      $app->awaitBootstrap();
    }
    return $app;
  }

  /**
   * 等待当前应用实例完成初始化
   *
   * 同一启动协程中的服务提供者仍可通过 factory 获取容器。
   *
   * @return void 应用已就绪或调用者正执行启动
   * @throws Throwable 启动失败或无法在非协程上下文阻塞等待
   */
  private function awaitBootstrap(): void
  {
    $caller = Coroutine::getCid();
    if ($this->bootstrapCoroutineId === $caller) {
      return;
    }
    if ($caller < 0) {
      throw new RuntimeException('无法在协程外等待应用初始化');
    }
    ($this->bootstrapCompletion ??= new Channel(1))->pop();
    if ($this->bootstrapFailure !== null) {
      throw $this->bootstrapFailure;
    }
    if ($this->bootstrapCoroutineId !== null) {
      throw new RuntimeException('等待应用初始化时被中断');
    }
  }

  /**
   * 获取应用已运行时长
   *
   * @return float 自启动以来的秒数（含微秒精度）
   */
  public function getUptime(): float
  {
    return microtime(true) - $this->startRunTime;
  }

  /**
   * 获取应用启动时间戳
   *
   * @return float 启动时的 Unix 时间戳（含微秒精度）
   */
  public function getStartRunTime(): float
  {
    return $this->startRunTime;
  }

  /**
   * 获取框架版本号
   *
   * @return string 语义化版本号
   */
  public function getVersion(): string
  {
    return self::VERSION;
  }

  /**
   * 获取配置文件目录路径
   *
   * @return string config 目录绝对路径
   */
  public function getConfigPath(): string
  {
    return $this->getRootPath() . DIRECTORY_SEPARATOR . 'config';
  }

  /**
   * 获取应用业务代码目录路径
   *
   * @return string app 目录绝对路径
   */
  public function getAppPath(): string
  {
    return $this->getRootPath() . DIRECTORY_SEPARATOR . 'app';
  }

  /**
   * 获取环境变量文件路径
   *
   * @return string .env 文件绝对路径
   */
  public function getEnvPath(): string
  {
    return $this->getRootPath() . DIRECTORY_SEPARATOR . '.env';
  }

  /**
   * 判断当前是否处于 debug 调试模式，从 Swoole 共享内存表中读取
   *
   * @return bool 开启调试返回 true
   */
  public function isDebug(): bool
  {
    $config = $this->_config->get('config');
    return is_array($config) && !empty($config['debug']);
  }

  /**
   * 析构时触发 AppDestroying 事件，供服务清理资源
   */
  public function __destruct()
  {
    $this->event->emit(FrameworkEvent::AppDestroying);
  }
}
