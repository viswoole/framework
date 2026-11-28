<?php

/**
 * 职责：管理队列恢复扫描定时器及退出清理；不处理任务状态与业务消费。
 */

declare(strict_types=1);

namespace Viswoole\Core\Server\Task;

use Closure;
use RuntimeException;
use Swoole\Timer;
use Throwable;
use Viswoole\Core\Server\Shutdown\ShutdownRuntime;

/**
 * 队列周期恢复的错峰定时器边界；不负责缓存认领或业务投递。
 */
final class TaskQueueRecoveryTimer
{
  /**
   * @var list<int> 当前 Worker 拥有的队列定时器
   */
  private static array $timerIds = [];
  /**
   * @var array<int,bool> 尚未触发的一次性容量唤醒，触发后立即移除避免常驻内存增长
   */
  private static array $deferredIds = [];
  /**
   * @var bool Worker退出后禁止继续安排任何领取或通知
   */
  private static bool $isStopped = false;
  /**
   * 启动错峰周期扫描
   *
   * 新Worker允许安排容量唤醒；原有周期继续兜底通知失败，创建失败只记录日志。
   *
   * @param int $interval 扫描周期，单位毫秒
   * @param Closure $recover 恢复扫描回调
   * @return void 周期扫描已尝试登记
   */
  public static function start(int $interval, Closure $recover): void
  {
    self::$isStopped = false;
    try {
      $timerId = Timer::after(random_int(1, $interval), static function () use ($interval, $recover): void {
        if (ShutdownRuntime::isStopping()) { return; }
        try {
          $tickId = Timer::tick($interval, $recover);
          if ($tickId === false) {
            throw new RuntimeException('创建任务队列周期扫描定时器失败');
          }
          self::$timerIds[] = $tickId;
        } catch (Throwable $exception) {
          TaskQueueLog::write('任务队列周期扫描未启动', ['exception' => (string)$exception]);
        }
      });
      if ($timerId === false) { throw new RuntimeException('创建任务队列错峰定时器失败'); }
      self::$timerIds[] = $timerId;
    } catch (Throwable $exception) {
      TaskQueueLog::write('任务队列错峰扫描未启动', ['exception' => (string)$exception]);
    }
  }

  /**
   * 安排受Worker退出管理的一次性唤醒
   *
   * 回调先注销自身，避免频繁容量提示累积定时器身份；停机或Worker退出后不再推进。
   *
   * @param int $delay 正延时毫秒数
   * @param Closure $callback 容量通知或补位回调
   * @return int|false 定时器身份或已停用
   * @throws Throwable 原生定时器创建异常由调用方隔离
   */
  public static function defer(int $delay, Closure $callback): int|false
  {
    if (self::$isStopped || ShutdownRuntime::isStopping()) { return false; }
    $timerId = null;
    $timerId = Timer::after(max(1, $delay), static function () use ($callback, &$timerId): void {
      unset(self::$deferredIds[$timerId]);
      if (!self::$isStopped && !ShutdownRuntime::isStopping()) { $callback(); }
    });
    if ($timerId !== false) { self::$deferredIds[$timerId] = true; }
    return $timerId;
  }

  /**
   * 查询Worker是否已退出停排
   *
   * defer返回false既可能是停机保护也可能是定时器创建故障；调用方据此区分，
   * 避免把Worker退出后的正常停排记为误导性故障日志。
   *
   * @return bool Worker退出后已拒绝一切排程时为true
   */
  public static function isStopped(): bool
  {
    return self::$isStopped;
  }

  /**
   * 停止Worker全部队列定时器
   *
   * 同时取消周期和一次性唤醒，reload退出也不得继续接收新任务。
   *
   * @return void 已取消定时器并拒绝后续排程
   */
  public static function stop(): void
  {
    self::$isStopped = true;
    foreach (array_keys(self::$deferredIds) as $timerId) {
      if (Timer::exists($timerId)) { Timer::clear($timerId); }
    }
    self::$deferredIds = [];
    foreach (self::$timerIds as $timerId) {
      if (Timer::exists($timerId)) { Timer::clear($timerId); }
    }
    self::$timerIds = [];
  }
}
