<?php

declare(strict_types=1);

/* 职责：提供容量通知的独立Swoole服务桩和真实Manager入口，不改变队列状态机。 */

namespace Viswoole\Tests\TaskQueue\Support;

use RuntimeException;
use Swoole\Server;
use Viswoole\Core\Server\Task\TaskManager;
use Viswoole\Core\Server\Task\TaskQueue;
use Viswoole\Core\Config;

/**
 * 不启动网络服务的IPC观察器
 */
final class CapacityWakeServer extends Server
{
  /**
   * @var int 本机进程身份
   */
  public $worker_id = 0;
  /**
   * @var bool 当前是否模拟Task Worker
   */
  public $taskworker = false;
  /**
   * @var array<string,mixed> 本机节点预算配置
   */
  public $setting = ['worker_num' => 1, 'task_worker_num' => 2, 'task_enable_coroutine' => true];
  /**
   * @var array<int,mixed> 已发送容量消息
   */
  public array $messages = [];
  /**
   * @var bool 是否注入IPC失败
   */
  public bool $hasSendFailure = false;
  /**
   * @var int 本机已投递任务数
   */
  public int $deliveries = 0;

  /**
   * 提供可接收任务的模拟进程
   *
   * 本夹具验证容量信号或传输失败，需要允许调度到达原生投递入口。
   *
   * @param int $worker_id 原生进程身份
   * @return int 可接收回调的状态
   */
  public function getWorkerStatus(int $worker_id = -1): int
  {
    return SWOOLE_WORKER_IDLE;
  }

  /**
   * 模拟本机IPC发送
   *
   * @param mixed $message 通知对象
   * @param int $dst_worker_id 接收进程
   * @return bool 是否发送成功
   */
  public function sendMessage(mixed $message, int $dst_worker_id): bool
  {
    $this->messages[] = $message;
    if ($this->hasSendFailure) { throw new RuntimeException('injected IPC failure'); }
    return $dst_worker_id === 0;
  }

  /**
   * 记录本机任务投递
   *
   * @param mixed $data 队列信封
   * @param int $dst_worker_id 目标进程
   * @param mixed $finish_callback 完成回调
   * @return int 原生任务编号
   */
  public function task(
    mixed $data,
    int $dst_worker_id = -1,
    mixed $finish_callback = null,
  ): int
  {
    return ++$this->deliveries;
  }
}

/**
 * 使用生产领取代码的可观察Manager
 */
final class CapacityWakeManager extends TaskManager
{
  /**
   * @var int 实际触发的领取入口次数
   */
  public int $rounds = 0;

  /**
   * 绑定真实独立队列
   *
   * @param TaskQueue $queue 独立队列
   * @param Config $config 本机并发配置
   * @return void 测试入口已绑定
   */
  public function __construct(TaskQueue $queue, Config $config)
  {
    $this->taskQueue = $queue;
    $this->config = $config;
    $this->instanceId = 'wake';
    $this->topics = ['known' => true];
  }

  /**
   * 转发内部容量消息
   *
   * @param Server $server 本机服务
   * @param int $source 来源进程
   * @param mixed $message 通知内容
   * @return void 提示已交给生产入口
   */
  public function signal(
    Server $server,
    int $source,
    mixed $message,
  ): void
  {
    $this->receiveCapacitySignal($server, $source, $message);
  }

  /**
   * 模拟周期兜底入口
   *
   * @param Server $server 当前服务
   * @return void 原有周期领取已推进
   */
  public function tick(Server $server): void
  {
    $this->recoverTasks($server);
  }

  /**
   * 计数并执行原有领取逻辑
   *
   * @param Server $server 本机服务
   * @return void 轮次已结束
   */
  protected function recoverTasks(Server $server): void
  {
    $this->rounds++;
    parent::recoverTasks($server);
  }
}
