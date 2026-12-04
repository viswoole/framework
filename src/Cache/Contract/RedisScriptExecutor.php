<?php

declare(strict_types=1);

/* 文件职责：声明单次 Redis 脚本执行能力，连接借还由驱动管理。 */

namespace Viswoole\Cache\Contract;

/**
 * 提供原生 EVAL 回复且保留已有显式会话
 */
interface RedisScriptExecutor
{
  /**
   * 在当前会话或临时连接中执行一个脚本
   *
   * 键由调用方按驱动前缀构造；仅借给本条命令的连接在返回或抛错时归还。
   *
   * @param string $script 固定 Lua 脚本
   * @param array<int,mixed> $arguments Redis 键及其后的脚本参数
   * @param int $keyCount 参数中键的数量
   * @return mixed 原生回复，显式事务或流水线中为排队结果
   * @throws \Throwable 命令不可用或执行失败
   */
  public function eval(string $script, array $arguments, int $keyCount): mixed;
}
