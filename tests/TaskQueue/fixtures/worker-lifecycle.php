<?php

declare(strict_types=1);

/* 职责：在启用监督进程的真实服务中验证重载排空和超时强停，不连接业务存储。 */

require __DIR__ . '/bootstrap.php';

use Viswoole\Core\Server\Shutdown\ShutdownRuntime;
use Viswoole\Core\Server\Worker\WorkerActivity;
use Viswoole\Core\Server\Worker\WorkerSupervisor;

// 超时强停是本用例预期结果，禁止原生死锁诊断污染 JSON 观测输出。
Swoole\Coroutine::set(['enable_deadlock_check' => false]);

$path = tempnam(sys_get_temp_dir(), 'worker-lifecycle-');
$isForced = getenv('WORKER_LIFECYCLE_FORCE') === '1';
$server = new Swoole\Http\Server('127.0.0.1', 0, SWOOLE_PROCESS);
$server->set(['worker_num' => 1, 'task_worker_num' => 1, 'task_enable_coroutine' => true,
  'reload_async' => true, 'max_wait_time' => 1, 'pid_file' => $path . '.pid', 'log_file' => $path . '.log']);
ShutdownRuntime::prepare();
WorkerSupervisor::prepare($server, ['heartbeat_seconds' => 1, 'task_seconds' => 2]);
$state = new Swoole\Atomic(0);
$completed = new Swoole\Atomic(0);
$original = new Swoole\Atomic(0);
$control = null;
$server->on('WorkerStart', static function ($server, int $id) use ($state, $completed, $original, $isForced, &$control): void {
  ShutdownRuntime::workerStarted($server, $id);
  if ($id !== 0) { return; }
  $control = Swoole\Timer::tick(20, static function () use ($server, $state, $completed, $original, $isForced): void {
    if ($state->get() === 0) { $state->set(1);
      $original->set(getmypid());
      $server->task('work'); }
    if ($state->get() === 2) {
      $state->set(3);
      if ($isForced) { posix_kill($server->getMasterPid(), SIGTERM); } else { $server->reload(); }
    }
    if (!$isForced && $state->get() === 3 && getmypid() !== $original->get() && $completed->get() === 1) {
      $state->set(4);
      posix_kill($server->getMasterPid(), SIGTERM);
    }
  });
});
$server->on('Task', static function () use ($state, $completed, $isForced): mixed {
  return ShutdownRuntime::runTask(static function () use ($state, $completed, $isForced): void {
    $state->set(2);
    Swoole\Coroutine::sleep($isForced ? 10 : 0.3);
    $completed->add();
  }, []);
});
$server->on('Request', static fn ($request, $response) => $response->end('ok'));
$server->on('Finish', static function (): void {});
$server->on('WorkerExit', static function () use (&$control): void {
  if ($control !== null && Swoole\Timer::exists($control)) { Swoole\Timer::clear($control); }
  ShutdownRuntime::workerExited();
});
$server->on('WorkerError', static fn ($server, int $id, int $pid) => WorkerActivity::failed($pid));
$server->on('BeforeShutdown', static fn ($server) => ShutdownRuntime::stopping($server));
$server->on('Shutdown', static fn ($server) => ShutdownRuntime::stopped($server));
$server->start();
$data = json_decode(file_get_contents($path . '.pid.shutdown.json'), true, flags: JSON_THROW_ON_ERROR);
$data['completed'] = $completed->get();
$data['reloaded'] = $state->get() === 4;
foreach (glob($path . '*') as $file) { unlink($file); }
echo json_encode($data, JSON_THROW_ON_ERROR);
