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

declare (strict_types=1);

namespace Viswoole\Log;

use Stringable;
use Swoole\Coroutine;
use WeakMap;
use Viswoole\Log\Contract\DriveInterface;

/**
 * 协程日志记录器，在协程生命周期内缓存日志并在析构时批量写入
 *
 * 每个协程持有独立的 Recorder 实例，析构时将缓存的日志通过驱动批量持久化，
 * 避免每条日志都触发 IO 操作。
 *
 * @see Drive 日志驱动基类
 */
class Recorder
{
  /**
   * @var WeakMap<self,bool>|null 仅索引当前进程有缓存的记录器，不延长协程生命周期
   */
  private static ?WeakMap $pending = null;

  /**
   * @var int 已进入驱动但尚未返回的批次数；文件 Hook 会在写入期间切换协程
   */
  private static int $writing = 0;

  /**
   * @var array 当前协程尚未交给驱动的日志
   */
  protected array $records = [];

  /**
   * @param DriveInterface $drive 关联的日志驱动，析构时调用其 save 方法
   */
  public function __construct(protected DriveInterface $drive)
  {

  }

  /**
   * 将一条日志追加到缓存队列
   *
   * @param string $level 日志级别
   * @param string|Stringable $message 日志消息
   * @param array $context 附加上下文信息
   */
  public function push(
    string $level,
    string|Stringable $message,
    array $context = [],
  ): void
  {
    $this->records[] = LogManager::createLogData($level, $message, $context);
    self::$pending ??= new WeakMap();
    self::$pending[$this] = true;
  }

  /**
   * 获取当前缓存的所有日志记录
   *
   * @return array 日志记录数组
   */
  public function get(): array
  {
    return $this->records;
  }

  /**
   * 析构时将缓存的日志批量写入驱动并清空缓存
   */
  public function __destruct()
  {
    $this->flush();
  }

  /**
   * 在用户进程确认排空前等待末批日志落盘
   *
   * 业务通道置闲后，其他协程的析构仍可能正在等待文件 IO。退出事件循环前必须让这些写入继续执行。
   *
   * @return void 当前进程内已登记的日志全部交给驱动且写入已返回
   */
  public static function drain(): void
  {
    do {
      foreach (self::$pending ?? [] as $recorder => $_) {
        $recorder->flush();
      }
      if (self::$writing > 0) {
        Coroutine::sleep(0.001);
      }
    } while (self::$writing > 0 || (self::$pending !== null && count(self::$pending) > 0));
  }

  /**
   * 提交一批尚未写入的记录
   *
   * 驱动可能让出协程；先移交批次所有权，避免停机扫描与析构重复提交同一记录。
   *
   * @return void 当前批次写入结束
   */
  private function flush(): void
  {
    if ($this->records === []) { return; }
    $records = $this->records;
    $this->clear();
    ++self::$writing;
    try {
      $this->drive->save($records);
    } finally {
      --self::$writing;
    }
  }

  /**
   * 清空已缓存的日志记录
   */
  public function clear(): void
  {
    $this->records = [];
    if (self::$pending !== null) { unset(self::$pending[$this]); }
  }
}
