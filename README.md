# Viswoole 核心依赖库

___

> 此仓库是[`Viswoole`](https://viswoole.com)框架的核心依赖存储库，需配合`Viswoole`框架使用。

## 文档

[Viswoole开发文档](https://viswoole.com)

### 安装

```bash
composer create-project viswoole/viswoole myProject
```

### 更新

```bash
composer update viswoole/framework
```

### 自定义用户进程的停机确认

在服务初始化后、启动前，调用 `ShutdownRuntime::registerUserProcess($server, $handler)` 注册用户进程，
其中 `$server` 为原生 Swoole 服务（可通过框架服务的 `getServer()` 取得）。该方法返回原生进程编号，
注册失败时返回 `false`。框架在每次子进程启动时重置确认状态，再向入口闭包传入
`Swoole\Process` 和 `UserProcessShutdown`。进程在停止接收新工作、排空在途工作并完成清理后，
调用回执对象的 `acknowledge()`，随后退出进程。

可通过第三个参数 `UserProcessOptions` 保留原有进程配置。例如，
`new UserProcessOptions(pipeType: 0, enableCoroutine: true)` 使用默认关闭的标准输入输出重定向，
禁用管道并启用协程。启用标准输入输出重定向时，Swoole 会创建管道，即使 `pipeType` 为 `0`。
省略整个配置参数时沿用 Swoole 默认值。

停机回执中的 `expected_user_processes`、`tracked_user_processes` 和
`pending_user_processes` 分别记录 Swoole 的用户进程数、登记的确认数、尚未确认排空的数量。
已经登记但未确认排空的进程会使回执为 `forced`。存在未登记的用户进程且没有其他强停证据时，回执为 `unconfirmed`。

### 事务提交后回调

`Db::afterCommit(Closure $callback): void` 在当前事务的最外层确认提交后执行无参数回调。`DbManager` 和 `ConnectManager` 同样提供该方法。

```php
Db::startTransaction(function (): void {
  // 在同库事务内保存业务数据及持久化任务意图。
  Db::afterCommit(static function (): void {
    // 发送仅用于加速的唤醒通知。
  });
});
```

- 内层提交只释放保存点，回调按顺序合并至父层；父层回滚也会删除已合并回调。
- 内层回滚只丢弃该层回调，同层重新开启事务不会恢复旧回调。
- 最外层确认提交并清理连接、重置事务上下文后逐条执行，回调可安全开启新事务。
- 回调异常通过数据库日志出口记录异常类型和代码，后续回调继续执行，原事务返回值不变。日志不可用时沿用该出口的降级机制。
- 没有事务时立即执行，沿用相同异常隔离规则；事务失效且仅允许回滚时拒绝登记。
- 提交抛出异常或驱动返回 `false`、回执未知、普通跨通道部分提交或 XA 未决时，不执行成功回调。XA 后台恢复不会补执行内存回调。
- 协程退出会主动回滚未结束事务并丢弃回调，回调捕获管理器形成循环引用也不依赖循环 GC 清理。
- 回调存于当前事务管理器内存，沿用现有协程上下文边界。进程退出、提交成功后回调执行前崩溃，都可能丢失回调。

回调用于提交后加速操作。需要可靠送达的工作须先在业务事务中持久化，并由恢复机制兜底，不能只依赖内存回调。

### 持久化异步任务的集群执行

`TaskManager::emit($topic, $data)` 持久化确认后返回队列身份，任务进入共享就绪队列，不在生产节点立即直投。每个实例的 Worker 0 按本机容量领取，再通过原生 Swoole 投给本机 Task Worker。业务不选择执行节点，立即任务和延迟任务交接后使用同一条框架执行链。

- 各节点必须使用同一应用的队列商店及键前缀，同时使用不同的 `task.instance_id`。不同应用使用独立商店命名空间，不能互相消费。
- 各节点部署相同业务代码、对象类型及主题；领取仅匹配当前已注册主题。节点不会把不认识的主题认领为自己的任务；本机有界扫描游标会继续向后推进并循环，避免未知主题长期挡住后续任务。
- 节点预算在协程模式下为实际 Task Worker 数乘 `task.concurrency_per_worker`（默认8），非协程模式每个进程按1计算。该值是节点持久化任务总预算，本机进程分配仍由 Swoole 决定；不限制同步任务和显式非持久化直投。
- Redis 原子状态变更同时检查节点剩余容量，投递中与运行中任务共同占用额度。领取前读取数量只做预筛，不能替代原子检查。
- 消费、续租、ACK、失败及人工重投沿用原状态机；自动转移节点不改变 `queueId`，人工重投保留 `originalQueueId`。
- 节点退出后，过期投递租约可被其他节点接管；运行租约过期沿原失败退避处理。旧令牌或错误节点的 IPC 信封不能消费新租约。重复投递仍要求业务幂等，不保证副作用恰好执行一次。
- 每轮最多32个成功投递且约50ms预算。Task Worker确认ACK或失败状态提交释放容量后，合并本机IPC提示唤醒Worker 0补位；提示不承载任务事实，失败不撤销队列结果。仍保留在途100ms检查及空闲1秒兜底，存储错误退避不被通知绕过；容量补位暂时无任务时仍保留下一个周期检查，仅正常周期空扫描进入空闲节流。单次存储调用仍受驱动超时约束；故障时保留任务交后续轮次恢复。
- `emitWait()`、`emitsWait()` 和 `emit(..., queue: false)` 继续本机执行。协程 Task Worker 的同步结果可通过 `TaskProxy::finish()` 显式返回。

`TaskQueue` 的低层默认 `enqueue()`/`persist()` 仍支持直接获取投递信封；`enqueue(..., ready: true)` 登记为共享待领取任务。框架 `TaskManager` 使用共享模式。`QueueStoreInterface` 的容量计数和 `updateQueue` 的 capacity 条件必须由驱动在同一原子操作中实现，不能使用先读数量后独立写入的方式替代。

集群验证位于 `tests/TaskQueue/ClusterDispatchTest.php` 与 `ClusterRuntimeTest.php`，分别覆盖真实 Redis 条件竞争以及两个真实 Swoole 节点的分担、容量、故障接管和本机同步调用。测试必须连接隔离 Redis。

### Worker 故障恢复与停机

框架在服务启动前分配共享观测表，并注册一个独立的监督用户进程。每个 HTTP/Task Worker 每 250ms 更新心跳；监督进程每 100ms 检查一次。监督进程不访问 Redis、不领取任务，也不执行业务。

#### 配置

在 `server.servers.<服务名>` 下设置 `worker_supervisor`，与 `options` 同级：

```php
'worker_supervisor' => [
  'heartbeat_seconds' => 30,
  'task_seconds' => 300,
],
```

两项均要求非负整数秒，0 分别关闭该项超时回收。省略时使用上面的默认值。`heartbeat_seconds` 表示事件循环停止更新心跳的允许时间；正常让出协程的长请求不会因请求时长触发此限制。`task_seconds` 从 Task 回调进入开始计算，包括同步任务与非持久化任务；后续进入的任务不会延长已运行任务的期限。它与入队有效期、Redis 执行租约、停机 `max_wait_time` 是不同的限制。

事件循环被阻塞，或任意任务超过执行期限时，监督进程核对 Worker 编号和 PID 后强杀整个 Worker，由 Swoole Manager 拉起替代实例。这会中断同一 Worker 内其他任务与请求。需要正常长时间运行的任务应调整服务级期限；0 会放弃该项保护。不要将心跳期限设置得接近日常 CPU 密集操作、GC 或宿主机调度暂停的时长。

#### 退出与队列恢复

在途计数按进程实例隔离。Manager 的 WorkerError 回调清理异常退出实例，并记录中断数量；替代 Worker 不继承旧计数。正常重载期间新旧实例可以并存，旧实例的 finally 只清理自身记录。

持久化任务在 Worker 中断后仍保留队列事实，按执行租约过期、失败退避、有限重试恢复，逻辑队列身份不变；超时回收不另外补发任务。旧令牌不能确认新租约。非持久化任务、HTTP 请求及同步调用不具有持久化重试保证。

此机制仍是至少一次执行。外部副作用成功后、ACK 前被强杀，可能重试执行；处理器必须使用业务唯一约束、状态条件或第三方幂等键。监督进程不会回滚已发生的外部副作用。

#### 优雅停机与重载

整服停机先设置共享停止标记，暂停新任务及恢复领取。监督进程停止回收并确认退出，将排空与强停交给原有停机协议。WorkerExit 只清理框架领取和心跳定时器，保留业务任务仍在使用的续租定时器。

停机期间异常中断的实例记录保留，用于将结果判为 forced，不能清理后伪报 graceful。用户进程预期数量通过共享原子变量传递，避免停机回调与最终回执处于不同进程时丢失信息。

#### 验证

`tests/TaskQueue/WorkerFaultTest.php` 使用独立进程组验证强杀、HTTP 事件循环阻塞、任务无限等待、正常重载排空、停机超时。`ClusterRuntimeTest.php` 使用独立 Redis 前缀验证单 Task Worker 强杀、执行超时重试及 Worker 0 重启后的队列领取。运行器清理整个测试进程组；不需要重启业务服务。
