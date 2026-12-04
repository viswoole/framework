<?php

declare(strict_types=1);

/* 职责：在多进程服务停机时核对实际日志文件、原生错误及进程退出结果。 */

namespace Viswoole\Tests\Log\Drives;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Viswoole\Core\Server\Shutdown\ServerProcessTree;

/**
 * 验证 SIGINT 到达时仍在协程内的末批记录。
 */
final class PendingLogShutdownTest extends TestCase
{
  /**
   * 提供服务接收请求与用户进程主动结束事件循环两种停机路径。
   *
   * @return array<string,array{string}> 进程角色
   */
  public static function processRoles(): array
  {
    return ['请求进程' => ['worker'], '用户进程' => ['user']];
  }

  /**
   * 等到记录写入协程缓存后触发停机，验证最终顺序及唯一性。
   *
   * @param string $role 持有缓存的进程角色
   * @return void 服务进程正常退出且所有待写消息恰好落盘一次
   */
  #[DataProvider('processRoles')]
  public function testStopDrainsPendingRecordsExactlyOnce(string $role): void
  {
    $directory = sys_get_temp_dir() . '/log-stop-' . bin2hex(random_bytes(6));
    mkdir($directory);
    $process = proc_open(
      [PHP_BINARY, __DIR__ . '/fixtures/viswoole-log-shutdown.php', $directory, $role],
      [['file', '/dev/null', 'r'], ['file', "$directory/output", 'w'], ['file', "$directory/output", 'a']],
      $pipes
    );
    self::assertIsResource($process);
    $tree = new ServerProcessTree(proc_get_status($process)['pid']);
    try {
      $deadline = microtime(true) + 6;
      while ((!is_file("$directory/started") || !is_file("$directory/pending")) && microtime(true) < $deadline && proc_get_status($process)['running']) { usleep(10000); }
      self::assertFileExists("$directory/started");
      self::assertFileExists("$directory/pending", (string)file_get_contents("$directory/output"));
      self::assertSame('32', file_get_contents("$directory/pending"));
      self::assertSame([], glob("$directory/messages/*/info/*.log"));
      $tree->isAlive();
      self::assertTrue(proc_terminate($process, SIGINT));
      $status = $this->waitForExit($process);
      $diagnostics = file_get_contents("$directory/output") . file_get_contents("$directory/server.log");
      self::assertDoesNotMatchRegularExpression('/deadlock|fatal error|warning|deprecated|abnormal exit/i', $diagnostics, $diagnostics);
      self::assertSame(0, $status['exitcode'], json_encode($status) . $diagnostics);
      self::assertFalse($tree->isAlive());
      self::assertFileExists("$directory/stopping");
      $receipt = json_decode(file_get_contents("$directory/master.pid.shutdown.json"), true, flags: JSON_THROW_ON_ERROR);
      self::assertSame('graceful', $receipt['status']);
      $files = glob("$directory/messages/*/info/*.log");
      self::assertCount(1, $files);
      $rows = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($files[0]));
      self::assertSame(array_map(static fn (int $n): string => "tail-$n", range(1, 32)), array_column($rows, 'message'));
    } finally {
      if ($tree->isAlive()) { $tree->forceKill(); }
      proc_close($process);
      $this->removeFixture($directory);
    }
  }

  /**
   * 等待子进程上报退出码
   *
   * 限时轮询以便在未退出时仍能读取原生服务的诊断并清理进程树。
   *
   * @param resource $process 启动服务的命令句柄
   * @return array 进程退出状态
   */
  private function waitForExit($process): array
  {
    $deadline = microtime(true) + 8;
    do {
      $status = proc_get_status($process);
      if (!$status['running']) { break; }
      usleep(10000);
    } while (microtime(true) < $deadline);
    return $status;
  }

  /**
   * 回收当前用例独享的日志目录
   *
   * 子目录必须先于其父目录删除。
   *
   * @param string $directory 本例临时目录
   * @return void 临时文件清理完成
   */
  private function removeFixture(string $directory): void
  {
    $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) { $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname()); }
    rmdir($directory);
  }
}
