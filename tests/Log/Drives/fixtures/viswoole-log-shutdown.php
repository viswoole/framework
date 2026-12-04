<?php

declare(strict_types=1);

/* 职责：启动真实 Swoole 服务，保持一批协程日志待写，直到框架收到停服信号。 */

use Swoole\Coroutine;
use Swoole\Event;
use Swoole\Process;
use Swoole\Runtime;
use Swoole\Server;
use Viswoole\Core\Server\ServerEventHook;
use Viswoole\Core\Server\Shutdown\ShutdownRuntime;
use Viswoole\Core\Server\Shutdown\UserProcessOptions;
use Viswoole\Core\Server\Shutdown\UserProcessShutdown;
use Viswoole\Log\Drives\File;

require dirname(__DIR__, 3) . '/TaskQueue/fixtures/shutdown-bootstrap.php';

define('SERVER_NAME', 'log_shutdown');
(new ReflectionProperty(Viswoole\Log\LogManager::class, 'toTheConsole'))->setValue(null, false);
$directory = $argv[1];
$GLOBALS['shutdownDirectory'] = $directory;
Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
ShutdownRuntime::prepare();
$server = new Server('127.0.0.1', 0, SWOOLE_PROCESS);
$server->set(['worker_num' => 1, 'max_wait_time' => 5, 'reload_async' => true,
  'log_file' => "$directory/server.log", 'pid_file' => "$directory/master.pid"]);
ServerEventHook::addEvent('start', static function () use ($directory): void { touch("$directory/started"); });
ServerEventHook::addEvent('receive', static function (): void {});
ServerEventHook::addEvent('beforeshutdown', static function () use ($directory): void {
  touch("$directory/stopping");
});
$record = static function () use ($directory): void {
  $file = new File(log_dir: "$directory/messages");
  foreach (range(1, 32) as $sequence) { $file->record('info', "tail-$sequence"); }
  file_put_contents("$directory/pending", (string)count($file->getRecord()));
};
if ($argv[2] === 'user') {
  ShutdownRuntime::registerUserProcess($server, static function (Process $process, UserProcessShutdown $receipt) use ($record): void {
    $isStopping = false;
    Process::signal(SIGTERM, static function () use (&$isStopping): void { $isStopping = true; });
    $record();
    while (!$isStopping) { Coroutine::sleep(0.005); }
    // 与常驻后台进程一致，确认在途工作完成后即结束事件循环。
    $receipt->acknowledge();
    Event::exit();
  }, new UserProcessOptions(pipeType: 0, enableCoroutine: true));
} else {
  ServerEventHook::addEvent('workerstart', static function () use ($directory, $record): void {
    Coroutine::create(static function () use ($directory, $record): void {
      $record();
      while (!is_file("$directory/stopping")) { Coroutine::sleep(0.005); }
    });
  });
}
foreach (ServerEventHook::getEventHooks() as $event => $handler) { $server->on($event, $handler); }
$server->start();
