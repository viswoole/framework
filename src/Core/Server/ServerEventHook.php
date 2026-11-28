<?php

/**
 * 职责：协调服务事件和退出清理；具体队列状态由任务模块管理。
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

declare (strict_types=1);

namespace Viswoole\Core\Server;

use Swoole\Process;
use Swoole\Server;
use Viswoole\Core\Server\Worker\WorkerActivity;
use Viswoole\Core\Console\Output;
use Viswoole\Core\Facade\Event;
use Viswoole\Core\FrameworkEvent;
use Viswoole\Core\Server\Shutdown\ShutdownRuntime;
use Viswoole\Core\Server\Shutdown\StopResult;
use Viswoole\Core\Server\Task\TaskQueueRecoveryTimer;
use Viswoole\Core\Server\Task\TaskQueueCapacitySignal;

/**
 * Swoole 服务端事件钩子，统一管理服务生命周期事件的注册与分发
 */
class ServerEventHook
{
  /**
   * @var array<string,callable[]> 已注册的事件处理器列表，键为事件名（小写），值为回调数组
   */
  protected static array $handles = [
    'start' => [[ServerEventHook::class, 'onStart']],
    'shutdown' => [[ServerEventHook::class, 'onShutdown']],
    'beforeshutdown' => [[ServerEventHook::class, 'onBeforeShutdown']],
    'workererror' => [[ServerEventHook::class, 'onWorkerError']],
    'workerexit' => [[ServerEventHook::class, 'onWorkerExit']],
    // 内置 workerStart 处理器必须排在最前：它将进程角色标记为 worker，
    // 连接池在 workerStart 中的 fill 依赖此标记判定"当前是合法的池归属进程"
    'workerstart' => [[ServerEventHook::class, 'onWorkerStart']],
  ];

  /**
   * @var array<int,callable> 内部容量消息接收器，与应用PipeMessage回调隔离
   */
  private static array $capacityHandlers = [];

  /**
   * 注册框架内部容量接收器
   *
   * 原生IPC共用事件，内部消息不能穿透业务回调的参数契约或被其异常阻断。
   *
   * @param callable $handler 容量消息回调
   * @return void 内部路由及原生事件已登记
   */
  public static function addCapacityHandler(callable $handler): void
  {
    self::$capacityHandlers[] = $handler;
    self::$handles['pipemessage'] ??= [];
  }

  /**
   * 批量注册事件处理器
   *
   * @param array<string,callable> $events 事件名称与回调的映射，键为事件名
   */
  public static function addEvents(array $events): void
  {
    $events = array_change_key_case($events);
    foreach ($events as $event => $callback) {
      self::addEvent($event, $callback);
    }
  }

  /**
   * 注册单个事件处理器，同一事件可注册多个回调
   *
   * @param string $event 事件名称，不区分大小写
   * @param callable $callback 事件触发时执行的回调函数
   */
  public static function addEvent(string $event, callable $callback): void
  {
    self::$handles[strtolower(trim($event))][] = $callback;
  }

  /**
   * 获取所有已注册事件的闭包列表，供 Swoole Server 注册事件时使用
   *
   * @return array<string,callable> 事件名到调度闭包的映射
   */
  public static function getEventHooks(): array
  {
    $events = [];
    foreach (array_keys(self::$handles) as $event) {
      $events[$event] = function (mixed ...$args) use ($event) {
        // 透传处理器返回值：Swoole 事件中仅 onTask 的返回值有语义（任务结果回传 Worker 进程）
        if ($event === 'task') {
          return ShutdownRuntime::runTask(fn (mixed ...$taskArgs): mixed => self::dispatch($event, $taskArgs), $args);
        }
        if (in_array($event, ['request', 'receive', 'packet', 'message'], true)) {
          return ShutdownRuntime::runRequest(fn (mixed ...$requestArgs): mixed => self::dispatch($event, $requestArgs), $args);
        }
        return self::dispatch($event, $args);
      };
    }
    return $events;
  }

  /**
   * 依次调用指定事件的所有已注册处理器
   *
   * 返回最后一个处理器的返回值。Swoole 全部服务端事件中仅 onTask 的
   * 返回值有语义（将任务结果回传给 Worker 进程并触发 onFinish），
   * 其余事件回调的返回值 Swoole 一律忽略；因此调度链路必须透传返回值，
   * 同一事件注册多个处理器时，仅最后一个处理器的返回值生效。
   * 内部容量消息只进入独立接收器，不穿透应用PipeMessage回调；普通IPC保持既有分发顺序。
   *
   * @param string $event 事件名称
   * @param array $args 传递给事件处理器的参数列表
   * @return mixed 最后一个处理器的返回值，无处理器时返回 null
   */
  private static function dispatch(string $event, array $args): mixed
  {
    $isCapacitySignal = $event === 'pipemessage' && ($args[2] ?? null) instanceof TaskQueueCapacitySignal;
    $handlers = $isCapacitySignal ? self::$capacityHandlers : (self::$handles[$event] ?? null);
    $result = null;
    if (!is_null($handlers)) {
      foreach ($handlers as $handler) {
        $result = invoke($handler, $args);
      }
    }
    return $result;
  }

  /**
   * 服务关闭前回调，触发 ServerShuttingDown 事件以允许执行清理工作
   *
   * @param Server $server Swoole 服务实例
   */
  private static function onBeforeShutdown(Server $server): void
  {
    ShutdownRuntime::stopping($server);
    // 触发服务关闭前事件，允许用户在服务关闭前执行一些清理工作
    Event::emit(FrameworkEvent::ServerShuttingDown, [$server]);
  }

  /**
   * 服务关闭回调，按在途回调计数和用户进程确认输出停机结果
   *
   * @param Server $server Swoole 服务实例
   */
  private static function onShutdown(Server $server): void
  {
    $result = ShutdownRuntime::stopped($server);
    // 主进程id
    $pid = $server->getMasterPid();
    // 服务名称
    $SERVER_NAME = strtoupper(SERVER_NAME);
    echo_log(
      $result->message(SERVER_NAME) . "($pid)",
      $SERVER_NAME,
      color    : Output::LABEL_COLOR[$result === StopResult::Graceful ? 'SUCCESS' : 'WARNING'],
      backtrace: 0
    );
  }

  /**
   * workerStart 回调，将当前进程标记为 worker 角色
   *
   * worker 与 task worker 均触发本事件（task worker 的 workerId >= worker_num），
   * 两者都是连接池的合法归属者，无需按 workerId 区分。manager 进程不触发
   * workerStart，保持继承自 master 的角色——连接池据此对非 worker 进程
   * 强制走一次性短连接。
   *
   * 声明为变参签名：显式消费 Swoole 传入的 ($server, $workerId) 实参，
   * 不依赖容器 injectParams 忽略多余实参的内部行为。
   */
  private static function onWorkerStart(mixed ...$args): void
  {
    ProcessRole::markAsWorker();
    ShutdownRuntime::workerStarted($args[0], $args[1]);
  }

  /**
   * 清理 Manager 已确认异常退出的旧实例
   *
   * @param Server $server 原生服务
   * @param int $workerId Worker 编号
   * @param int $workerPid 异常退出的 PID
   * @param int $exitCode 退出码
   * @param int $signal 退出信号
   * @return void 在途计数不污染替代实例
   */
  private static function onWorkerError(Server $server, int $workerId, int $workerPid, int $exitCode, int $signal): void
  {
    WorkerActivity::failed($workerPid);
  }

  /**
   * 停止框架领取与心跳，允许业务任务继续排空
   *
   * @return void 不清理业务定时器或任务续租定时器
   */
  private static function onWorkerExit(): void
  {
    TaskQueueRecoveryTimer::stop();
    ShutdownRuntime::workerExited();
  }

  /**
   * 服务启动回调，输出启动信息、监听 SIGINT 信号以安全关闭服务，并触发 ServerStarted 事件
   *
   * @param Server $server Swoole 服务实例
   */
  private static function onStart(Server $server): void
  {
    ShutdownRuntime::started($server);
    $pid = $server->getMasterPid();
    // 服务名称
    $SERVER_NAME = strtoupper(SERVER_NAME);
    echo_log(
      "🚀 服务已启动，正在运行...($pid)",
      $SERVER_NAME,
      color    : Output::LABEL_COLOR['SUCCESS'],
      backtrace: 0
    );
    // 监听SIGINT信号，将服务安全关闭，以释放资源
    Process::signal(SIGINT, function () use ($server, $SERVER_NAME, $pid) {
      echo_log(
        "🛑 捕获到中断信号SIGINT，正在释放资源...($pid)",
        $SERVER_NAME,
        color    : Output::LABEL_COLOR['WARNING'],
        backtrace: 0
      );
      // 关闭服务
      $result = $server->shutdown();
      if (!$result) {
        echo_log(
          "❌ 服务关闭失败，请检查服务状态！($pid)",
          $SERVER_NAME,
          color    : Output::LABEL_COLOR['ERROR'],
          backtrace: 0
        );
      }
    });
    Event::emit(FrameworkEvent::ServerStarted, [$server]);
  }
}
