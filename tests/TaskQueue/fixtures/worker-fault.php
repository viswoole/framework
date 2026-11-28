<?php

declare(strict_types=1);

/* 职责：在独立服务中强杀一个 Task Worker，观察替代实例与停机回执。 */

require __DIR__ . '/bootstrap.php';

use Viswoole\Core\Server\Shutdown\ShutdownRuntime;

$path = tempnam(sys_get_temp_dir(), 'worker-fault-');
$server = new Swoole\Http\Server('127.0.0.1', 0, SWOOLE_PROCESS);
$server->set(['worker_num' => 1, 'task_worker_num' => 1, 'task_enable_coroutine' => true,
  'reload_async' => true, 'max_wait_time' => 1, 'pid_file' => $path . '.pid', 'log_file' => $path . '.log']);
ShutdownRuntime::prepare();
if (class_exists(Viswoole\Core\Server\Worker\WorkerSupervisor::class)) {
  Viswoole\Core\Server\Worker\WorkerSupervisor::prepare($server, ['heartbeat_seconds' => 1, 'task_seconds' => 2]);
}
$state = new Swoole\Atomic(0);
$old = new Swoole\Atomic(0);
$server->on('WorkerStart', static function ($server, int $id) use ($state, $old): void {
  if (method_exists(ShutdownRuntime::class, 'workerStarted')) { ShutdownRuntime::workerStarted($server, $id); }
  if ($id === 0) {
    Swoole\Timer::tick(30, static function () use ($server, $state, $old): void {
      if ($state->get() === 0) { $state->set(1);
        $server->task('work'); }
      if ($state->get() === 2 && $server->getWorkerPid(1) !== $old->get()) {
        $state->set(3);
        posix_kill($server->getMasterPid(), SIGTERM);
      }
    });
    Swoole\Timer::after(6000, static fn () => $server->shutdown());
  }
});
$server->on('WorkerError', static function ($server, int $id, int $pid): void {
  if (class_exists(Viswoole\Core\Server\Worker\WorkerActivity::class)) {
    Viswoole\Core\Server\Worker\WorkerActivity::failed($pid);
  }
});
$server->on('Task', static function ($server, $task) use ($state, $old): mixed {
  return ShutdownRuntime::runTask(static function () use ($state, $old): void {
    $old->set(getmypid());
    $state->set(2);
    posix_kill(getmypid(), SIGKILL);
  }, []);
});
$server->on('Request', static fn ($request, $response) => $response->end('ok'));
$server->on('Finish', static function (): void {});
$server->on('WorkerExit', static function (): void {
  if (method_exists(ShutdownRuntime::class, 'workerExited')) { ShutdownRuntime::workerExited(); }
});
$server->on('BeforeShutdown', static fn ($server) => ShutdownRuntime::stopping($server));
$server->on('Shutdown', static fn ($server) => ShutdownRuntime::stopped($server));
$server->start();
$data = json_decode(file_get_contents($path . '.pid.shutdown.json'), true, flags: JSON_THROW_ON_ERROR);
$data['respawned'] = $state->get() === 3;
foreach (glob($path . '*') as $file) { unlink($file); }
echo json_encode($data, JSON_THROW_ON_ERROR);
