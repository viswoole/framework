<?php

declare(strict_types=1);

/* 职责：按本机容量从共享队列领取并投给本机 Task Worker，不选择远端节点或执行处理器。 */

namespace Viswoole\Core\Server\Task;

use InvalidArgumentException;
use Swoole\Server as SwooleServer;
use Throwable;
use Viswoole\Core\Server\Shutdown\ShutdownRuntime;

/**
 * 所有节点使用同一套正常领取与故障恢复入口
 */
trait TaskClusterDispatch
{
  /**
   * @var int 下一次优先检查的本机 Task Worker 相对序号
   */
  private int $nextTaskWorker = 0;
  /**
   * @var bool 当前 Worker 是否有尚未结束的领取轮次
   */
  private bool $isQueueDispatching = false;
  /**
   * @var bool 并发预算配置校验失败后停用本进程领取，避免每轮重复记日志
   */
  private bool $isCapacityConfigInvalid = false;
  /**
   * @var float 当前 Worker 下一次允许查询共享队列的时间
   */
  private float $nextQueueScanAt = 0;
  /**
   * @var bool 领取期间收到容量提示，轮次结束后必须再检查
   */
  private bool $needsCapacityScan = false;
  /**
   * @var int|null 当前Worker合并后的容量唤醒定时器
   */
  private ?int $capacityWakeTimer = null;
  /**
   * @var bool 存储异常期间保留原有一秒退避，通知不得绕过
   */
  private bool $isQueueBackoff = false;
  /**
   * @var bool 当前由容量提示补位，空结果不能提前将周期兜底降为一秒空闲
   */
  private bool $isCapacityScan = false;

  /**
   * 注册本机队列消费调度
   *
   * 每节点仅 HTTP Worker 0 推动领取，Task Worker 不建立重复扫描器。
   *
   * @param SwooleServer $server 原生服务
   * @param int $workerId 当前 Worker 身份
   * @return void 领取定时器已尝试注册
   */
  protected function startQueueRecovery(SwooleServer $server, int $workerId): void
  {
    if ($server->taskworker || $workerId !== 0) { return; }
    try {
      if (!TaskQueue::isSupported($this->queueStore())) { return; }
      $this->taskQueue();
    } catch (Throwable $error) {
      TaskQueueLog::write('任务队列缓存商店不可用，恢复扫描已跳过', ['exception' => (string)$error]);
      return;
    }
    $recover = function () use ($server): void { $this->recoverTasks($server); };
    $recover();
    // 有在途任务时每100ms检查容量，空闲时在内存中节流为1秒，不做生产节点优先直投。
    TaskQueueRecoveryTimer::start(100, $recover);
  }

  /**
   * 领取本机能够承接的任务
   *
   * 重入保护避免 Redis 协程挂起时并发扫描；容量最终由任务状态提交脚本原子复核。
   *
   * @param SwooleServer $server 本机投递入口
   * @return void 有界轮次已结束
   */
  protected function recoverTasks(SwooleServer $server): void
  {
    if ($this->isQueueDispatching || $this->isCapacityConfigInvalid
      || ShutdownRuntime::isStopping() || microtime(true) < $this->nextQueueScanAt) { return; }
    $this->isQueueBackoff = false;
    $this->isQueueDispatching = true;
    $this->nextQueueScanAt = microtime(true) + 1;
    try {
      $capacity = $this->queueCapacity($server);
      if ($capacity === 0) { return; }
      $queue = $this->taskQueue();
      $active = $queue->assignedCount($this->instanceId);
      $processed = $queue->recover(fn (array $data): int|false|null => $this->dispatchLocally($server, $data), [
        'instanceId' => $this->instanceId, 'capacity' => $capacity, 'topics' => array_keys($this->topics),
        'canContinue' => fn (): bool => !ShutdownRuntime::isStopping() && $this->idleTaskWorker($server) !== null,
      ]);
      // 容量补位可能恰在两次入队之间；只有常规周期空扫描才能进入一秒节流，避免ACK把下一批任务推迟。
      if ($active > 0 || $processed > 0 || $this->isCapacityScan) { $this->nextQueueScanAt = 0; }
    } catch (InvalidArgumentException $error) {
      // 配置错误无法自行恢复，记录一次并停用本进程领取，避免周期日志洪泛。
      $this->isCapacityConfigInvalid = true;
      TaskQueueLog::write('任务并发预算配置无效，本进程领取已停用', ['exception' => (string)$error]);
    } catch (Throwable $error) {
      $this->isQueueBackoff = true;
      TaskQueueLog::write('队列恢复异常，将于下个周期重试', ['exception' => (string)$error]);
    } finally {
      $this->isQueueDispatching = false;
      if ($this->needsCapacityScan) { $this->scheduleCapacityScan($server); }
    }
  }

  /**
   * 接收本机Task Worker的容量提示
   *
   * 不信任通知携带容量事实，仍通过共享队列CAS复核；其他业务IPC不参与本入口。
   *
   * @param SwooleServer $server 当前服务
   * @param int $sourceWorkerId 消息来源进程
   * @param mixed $message 原生IPC消息
   * @return void 有效提示已合并
   */
  protected function receiveCapacitySignal(
    SwooleServer $server,
    int $sourceWorkerId,
    mixed $message,
  ): void
  {
    $firstTaskWorker = (int)($server->setting['worker_num'] ?? 0);
    $taskWorkers = (int)($server->setting['task_worker_num'] ?? 0);
    if (!$message instanceof TaskQueueCapacitySignal || $server->taskworker || $server->worker_id !== 0
      || $sourceWorkerId < $firstTaskWorker || $sourceWorkerId >= $firstTaskWorker + $taskWorkers
      || ShutdownRuntime::isStopping() || $this->isCapacityConfigInvalid) { return; }
    if ($this->isQueueBackoff && microtime(true) < $this->nextQueueScanAt) { return; }
    $this->needsCapacityScan = true;
    $this->scheduleCapacityScan($server);
  }

  /**
   * 合并通知并在当前轮次结束后补查
   *
   * 正延时让出事件循环；领取中的提示保留标记，由finally安排，不重入或递归领取。
   *
   * @param SwooleServer $server 本机投递服务
   * @return void 补查已安排或留待当前轮次结束
   */
  private function scheduleCapacityScan(SwooleServer $server): void
  {
    if ($this->isQueueDispatching || $this->capacityWakeTimer !== null) { return; }
    if (ShutdownRuntime::isStopping() || $this->isCapacityConfigInvalid || $this->isQueueBackoff) {
      $this->needsCapacityScan = false;
      return;
    }
    try {
      $timer = TaskQueueRecoveryTimer::defer(2, function () use ($server): void {
        $this->capacityWakeTimer = null;
        if ($this->isQueueDispatching) { $this->needsCapacityScan = true;
          return; }
        $this->needsCapacityScan = false;
        if (ShutdownRuntime::isStopping() || $this->isCapacityConfigInvalid || $this->isQueueBackoff) { return; }
        $this->nextQueueScanAt = 0;
        $this->isCapacityScan = true;
        try { $this->recoverTasks($server); } finally { $this->isCapacityScan = false; }
      });
      if ($timer === false) {
        // Worker退出后的停排保护同样返回false，静默跳过，只对真实创建故障留痕。
        if (!TaskQueueRecoveryTimer::isStopped()) { TaskQueueLog::write('容量补位定时器创建失败，等待周期领取'); }
        return;
      }
      $this->capacityWakeTimer = $timer;
    } catch (Throwable $error) {
      $this->needsCapacityScan = false;
      TaskQueueLog::write('容量补位安排失败，等待周期领取', ['exception' => (string)$error]);
    }
  }

  /**
   * 计算本机持久化任务预算
   *
   * 非协程任务按进程数计算，协程任务使用每进程预算汇总为节点上限；实际投递还须找到可接收 IPC 的进程。
   *
   * @param SwooleServer $server 实际运行配置
   * @return int 本机队列任务并发上限，无 Task Worker 时为0
   * @throws InvalidArgumentException 协程预算无效
   */
  private function queueCapacity(SwooleServer $server): int
  {
    $workers = (int)($server->setting['task_worker_num'] ?? 0);
    $value = $this->config->get('task.concurrency_per_worker', 8);
    // 环境变量与部分配置来源产生数字字符串，统一归一化为整数后再校验范围。
    $concurrency = is_numeric($value) ? (int)$value : 0;
    if ($concurrency < 1 || $concurrency > 1024) {
      throw new InvalidArgumentException('任务协程预算必须为1到1024的整数');
    }
    return $workers * (!empty($server->setting['task_enable_coroutine']) ? $concurrency : 1);
  }

  /**
   * 从轮转位置寻找可接收下一次回调的进程
   *
   * 原生状态使用绝对 Worker ID，task() 接收相对序号。已让出执行权的协程
   * 仍占节点在途预算，但其进程可以接收其他任务。
   *
   * @param SwooleServer $server 本机原生服务
   * @return int|null 可接收任务的相对进程序号，全忙时为空
   */
  private function idleTaskWorker(SwooleServer $server): ?int
  {
    $count = (int)$server->setting['task_worker_num'];
    $first = (int)($server->setting['worker_num'] ?? 1);
    for ($offset = 0; $offset < $count; ++$offset) {
      $index = ($this->nextTaskWorker + $offset) % $count;
      if ($server->getWorkerStatus($first + $index) === SWOOLE_WORKER_IDLE) { return $index; }
    }
    return null;
  }

  /**
   * 把已分配任务交给本机 Swoole
   *
   * 停机竞争和 IPC 失败仍由队列状态机释放资格、恢复投递，不转发至其他节点。
   *
   * @param SwooleServer $server 本机服务
   * @param array $data 不透明队列信封
   * @return int|false|null 原生投递结果；空值表示尚未调用原生投递，本轮应让出容量
   */
  private function dispatchLocally(SwooleServer $server, array $data): int|false|null
  {
    if (ShutdownRuntime::isStopping()) { return false; }
    try {
      // Redis 领取会让出协程，原先空闲的进程可能已忙。交接前复核，避免全忙时继续排入 IPC。
      $worker = $this->idleTaskWorker($server);
      if ($worker === null) { return null; }
      $this->nextTaskWorker = $worker + 1;
      $result = $server->task($data, $worker);
      if ($result === false) { TaskQueueLog::write('队列任务本机投递失败：' . $data['queueId'], ['topic' => $data['topic'], 'attempts' => $data['attempts'] ?? 0]); }
      return $result;
    } catch (Throwable $error) {
      TaskQueueLog::write('队列任务本机投递异常：' . $data['queueId'], ['exception' => (string)$error]);
      return false;
    }
  }
}
