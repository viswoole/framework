<?php

declare(strict_types=1);

/* 职责：启动命令行不含框架名的本地服务，以真实生命周期回执验证停服识别。 */

use Swoole\Http\Server;
use Viswoole\Core\Server\Shutdown\ShutdownRuntime;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$server = new Server('127.0.0.1', 0);
$server->set(['worker_num' => 1, 'max_wait_time' => 2, 'reload_async' => true, 'pid_file' => $argv[1]]);
ShutdownRuntime::prepare();
$server->on('start', ShutdownRuntime::started(...));
$server->on('request', static fn ($request, $response) => $response->end('ok'));
$server->start();
