<?php

// +----------------------------------------------------------------------
// | swoole服务配置文件
// +----------------------------------------------------------------------

declare(strict_types=1);

use Swoole\Constant;
use Swoole\Http\Server as httpServer;
use Viswoole\HttpServer\Exception\HttpExceptionHandle;
use Viswoole\HttpServer\HttpEventHandle;

return [
  // 默认启动的服务
  'default_start_server' => env('default_start_server', 'http'),
  // 服务定义
  'servers' => [
    'http' => [
      // Worker 故障监控配置，与原生 options 同级。
      // 超时后强杀整个 Worker，由 Swoole Manager 重新拉起。
      // 同进程内其他任务和请求也会中断；持久化任务按队列租约和重试策略恢复。
      'worker_supervisor' => [
        // Worker 事件循环连续多久未更新心跳，判定为挂死，单位：秒；0 关闭此项检测。
        // 心跳每 250ms 更新；正常让出协程的长任务不会仅因运行时间长触发此项回收。
        // CPU 密集计算、阻塞调用也会使心跳停滞，应按正常连续阻塞时长留足余量。
        'heartbeat_seconds' => 30,

        // 单次 Task 回调的最长执行时间，单位：秒，从进入回调开始计算；0 关闭此项限制。
        // 即使心跳正常、队列租约持续续期，超时仍会回收整个 Task Worker。
        // 适用于持久化、非持久化和同步任务；不限制 HTTP 请求时长。
        // 与任务入队有效期、执行租约和优雅停机等待时间无关；正常长任务需调大此值。
        'task_seconds' => 300,
      ],
      // 服务类型
      'type' => httpServer::class,
      // 服务异常处理类
      'exception_handle' => HttpExceptionHandle::class,
      // 构造参数，参考 https://wiki.swoole.com/#/server/methods?id=__construct
      'construct' => [
        // 指定监听的 IP 地址。
        'host' => '0.0.0.0',
        // 指定监听的端口
        'port' => 9501,
        // 运行模式
        'mode' => SWOOLE_PROCESS,
        // Server 的类型
        'sock_type' => SWOOLE_SOCK_TCP,
      ],
      'options' => [
        // 上传文件最大尺寸，单位 KB
        Constant::OPTION_UPLOAD_MAX_FILESIZE => 5 * 1024,
        // 启用 HTTP2 协议解析
        Constant::OPTION_OPEN_HTTP2_PROTOCOL => true,
        // 如果需要 SSL 访问，则需配置 Constant::OPTION_SSL_CERT_FILE 和 Constant::OPTION_SSL_KEY_FILE
        // 进程守护运行
        Constant::OPTION_DAEMONIZE => false,
        // 任务进程数量，最大值不得超过 swoole_cpu_num() * 1000，0 代表不开启
        Constant::OPTION_TASK_WORKER_NUM => swoole_cpu_num(),
        // 任务协程
        Constant::OPTION_TASK_ENABLE_COROUTINE => true
      ],
      'events' => [
        // HTTP请求处理
        Constant::EVENT_REQUEST => [HttpEventHandle::class, 'onRequest']
      ]
    ]
  ],
  // 全局配置
  'options' => [
    // 一键协程化 Hook 函数范围，参考 https://wiki.swoole.com/#/server/setting?id=hook_flags
    Constant::OPTION_HOOK_FLAGS => SWOOLE_HOOK_ALL,
    // 是否启用异步风格服务器的协程支持
    Constant::OPTION_ENABLE_COROUTINE => true,
    // 优雅退出允许已启动的任务协程完成；服务级 options 可覆盖等待秒数。
    Constant::OPTION_RELOAD_ASYNC => true,
    // 任务需在此窗口内结束；CLI 等待 2 倍窗口再加 5 秒，避免提前强杀。
    Constant::OPTION_MAX_WAIT_TIME => (int)(env('server.max_wait_time') ?? 60),
    // 最大协程数
    Constant::OPTION_MAX_CONCURRENCY => 100000,
    // 进程守护运行
    Constant::OPTION_DAEMONIZE => false,
    // 进程守护运行时的日志输出路径
    Constant::OPTION_LOG_FILE => BASE_PATH . '/runtime/sysLog.log',
    // 工作进程数量
    Constant::OPTION_WORKER_NUM => swoole_cpu_num(),
    // 任务进程数量，最大值不得超过 swoole_cpu_num() * 1000，0 代表不开启
    Constant::OPTION_TASK_WORKER_NUM => 0,
    // 最大请求数，0 为不限制
    Constant::OPTION_MAX_REQUEST => 100000,
    // 客户端连接的缓冲区长度
    Constant::OPTION_SOCKET_BUFFER_SIZE => 2 * 1024 * 1024,
    // 发送输出缓冲区内存尺寸
    Constant::OPTION_BUFFER_OUTPUT_SIZE => 2 * 1024 * 1024,
    // 数据包最大尺寸，最小 64K
    Constant::OPTION_PACKAGE_MAX_LENGTH => 2 * 1024 * 1024,
    // 日志输出等级
    Constant::OPTION_LOG_LEVEL => SWOOLE_LOG_WARNING
  ],
  // 全局事件
  'events' => []
];
