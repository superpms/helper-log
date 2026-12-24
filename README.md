# superpms/helper-log

PHP 8.2+ 日志信封与统一日志中心客户端。通过 superpms/helper-micro-app 访问 SMAC 服务 superpms/log。宿主使用同系列 v1.0 开发分支时，Composer 根项目需允许这些开发依赖。

## 提交和关联

宿主按现有方式初始化 superpms/helper-tools 的 Snowflake 机器号。客户端连接参数由宿主的私有部署配置提供。

```php
use pms\helper\log\Log;

$log = new Log($baseUrl, $apiKey);
$task = $log->session('server', 'ai_router_execute');
$started = (int) floor(microtime(true) * 1000);

$receipt = $log->submit(
    $task->event('channel_selected', ['model' => 'image']),
    $task->httpClient(
        'generate', 'POST', 'https://example.test/generate',
        ['headers' => ['Accept' => 'application/json'], 'body' => ['prompt' => '山景']],
        ['status' => 200, 'body' => ['data' => [['b64_json' => 'AAAA']]]],
        duration: 152,
    ),
    $task->worker('generate', ['status' => 'success'], duration: 160, time: $started),
);
$job = $log->job($receipt['delivery_id']);
```

会话对象只构建数组，调用 submit 才会投递。单条与批量共用一个接口，每批 1 至 500 条，序列化后遵守 SMAC 的 8 MiB 消息限制。投递返回 accepted 和 delivery_id。任务成功时 result.log_ids 给出已写入的标识，result.skipped 为停用的记录数。传输异常和业务错误沿框架异常链返回。

将 $task->traceId 随内部请求、队列消息传给下一个处理方。继续同一会话时显式提供标识。

```php
$remote = $log->session('aiRouter', 'Generate', $task->traceId);
$log->submit($remote->httpServer(
    'generate', '127.0.0.1', 'POST', '/generate',
    ['headers' => [], 'query' => [], 'body' => ['prompt' => '山景']],
    ['status' => 200, 'headers' => [], 'body' => ['ok' => true]],
));
```

同一会话的各条日志平级。time 及 duration 使用毫秒。未传 time 时使用构建时间，记录执行起点时请传入起始时间。外部回调原文作为 request.body 字符串传入，解密结果通过同会话的 event 提交。请求连接失败时 httpClient 的 response 传 null，并提供 error。

## 进程日志

进程启动时由宿主生成一次雪花字符串 process_id。生命周期记录使用该标识作为 trace_id，任务执行中的进程输出沿用任务会话，并在 payload 中携带 process_id。

```php
$process = $log->session('server', 'notify-send-queue-worker', $processId);
$log->submit($process->process('started', ['process_id' => $processId, 'pid' => getmypid()]));
$log->submit($task->process('output', ['process_id' => $processId, 'text' => $line]));
```

process 的参数顺序与 worker 相同，数据内容由调用方定义。

## 内容处理

构建器对日志副本递归处理媒体 Data URI、b64_json、b64、image_base64、audio_base64、video_base64、带媒体 MIME 的 data 和文件载体 files[].content。替换内容为 _omitted 与编码长度 length。原始 JSON body 仅在命中清理规则时重新编码。普通 URL、签名、回调密文按原值保留。

信封按提交方提供的原值保留请求头、查询参数、URL、表单、JSON 字段和事件数据，包括 Authorization、Cookie、X-Micro-App-*。内容处理仅针对上述 Base64 媒体。

## 查询与保留策略

```php
$page = $log->trace($task->traceId);
if ($page['list']) {
    $detail = $log->item($page['list'][0]['log_id']);
}
$recent = $log->read(['service' => 'server', 'source' => 'ai_router_execute', 'limit' => 50]);
$policies = $log->policies();
$log->savePolicy('server', 'ai_router_execute', 'worker', 'generate', 30, true);
```

read 支持 service、source、type、key、level、start、end、cursor、limit。时间窗包含起点，排除终点。下一页传入上一次的 next。trace 按发生时间正序，read 倒序。详情通过 item 读取。策略变更作用于后续写入，配置天数范围 1 至 3650。

## 本地验证

```sh
composer validate --strict
php -d zend.assertions=1 -d assert.exception=1 tests/envelope.php
```
