<?php

declare(strict_types=1);

/* 文件职责：记录真实 Swoole 投递边界，以有界屏障重现五个任务进程同时忙碌。 */

namespace Viswoole\Tests\TaskQueue\Support;

use Swoole\Atomic;
use Swoole\Http\Server;

/**
 * 仅在进程级回归中观察原生投递和处理器生命周期。
 */
final class TaskDispatchTraceServer extends Server
{
  /**
   * @var Atomic 跨进程确认处理器已开始，避免把尚未读取 IPC 的进程当作已忙
   */
  private Atomic $started;

  /**
   * 创建独立回环服务
   *
   * 原子计数在 fork 前分配，所有子进程观察同一份起始屏障。
   *
   * @param int $port 隔离节点端口
   * @param string $tracePath 本轮独占的时序文件
   */
  public function __construct(int $port, private readonly string $tracePath)
  {
    parent::__construct('127.0.0.1', $port, SWOOLE_PROCESS);
    $this->started = new Atomic();
  }

  /**
   * 记录交接时的原生空闲数
   *
   * 前五笔分别等待处理器已进入，再让框架决定下一笔，避免依赖 IPC 到达时机。
   *
   * @param mixed $data 生产调度信封
   * @param int $dst_worker_id 原生目标进程
   * @param mixed $finish_callback 完成回调
   * @return int|false 原生投递结果
   */
  public function task(
    mixed $data,
    int $dst_worker_id = -1,
    mixed $finish_callback = null,
  ): int|false
  {
    $before = $this->started->get();
    $this->record('dispatch', $data['queueId']);
    $result = parent::task($data, $dst_worker_id, $finish_callback);
    $deadline = microtime(true) + 0.5;
    while ($result !== false && $before < 5 && $this->started->get() === $before && microtime(true) < $deadline) {
      usleep(100);
    }
    return $result;
  }

  /**
   * 模拟进入协程等待前的同步工作
   *
   * 五个进程短暂同时占用事件循环，之后处理器仍会让出协程以验证并发。
   *
   * @param string $id 持久化任务身份
   * @return void 已通过同步阶段
   */
  public function beginTask(string $id): void
  {
    $this->record('start', $id);
    if ($this->started->add() <= 5) { (new Atomic())->wait(0.35); }
  }

  /**
   * 追加可跨进程对齐的事件
   *
   * 每次记录持有独占文件锁，单调时钟不受本机时钟校准影响。
   *
   * @param string $phase 投递、开始或完成
   * @param string $id 队列任务身份
   * @return void 本条记录已写入
   */
  public function record(string $phase, string $id): void
  {
    $event = ['phase' => $phase, 'id' => $id, 'ns' => hrtime(true), 'worker' => $this->worker_id,
      'idle' => $this->stats()['task_idle_worker_num']];
    file_put_contents($this->tracePath, json_encode($event, JSON_THROW_ON_ERROR) . PHP_EOL, FILE_APPEND | LOCK_EX);
  }
}
