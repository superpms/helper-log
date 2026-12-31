# superpms/helper-log

PHP 8.2+ 结构化日志信封。业务端传入服务名、来源和十进制字符串 trace_id，使用 `Session` 构建标准记录。包内只处理信封和内容副本。连接登记、投递、查询及策略管理均由使用方的微服务调用框架负责。

## 构建与关联

```php
use pms\helper\log\Session;

$task = new Session('server', 'ai_router_execute', $traceId);
$records = [
    $task->event('channel_selected', ['model' => 'image']),
    $task->worker('generate', ['status' => 'success'], duration: 160),
];

$remote = new Session('superpms/aiRouter', 'Execute', $task->traceId);
$received = $remote->httpServer(
    'generate', '127.0.0.1', 'POST', '/generate',
    ['headers' => [], 'query' => [], 'body' => ['prompt' => '山景']],
    ['status' => 200, 'headers' => [], 'body' => ['ok' => true]],
);
foreach (Session::batches([...$records, $received], $gateway) as $batch) {
    $submit($batch);
}
```

调用方提供投递函数。每批最多 500 条，构造器为每条记录附加网关名称，保留原有顺序。同一会话的各条日志平级。time 及 duration 使用毫秒。未传 time 时使用构建时间，记录执行起点时请传入起始时间。外部回调原文作为 request.body 字符串传入，解密结果通过同会话的 event 提交。请求连接失败时 httpClient 的 response 传 null，并提供 error。

## 出站 HTTP

将同一份 `pms\helper\fetch\Envelope` 交给发送端和日志构建器。业务端负责将构建好的 `http_client` 记录投递到日志服务。

```php
$start = (int)(microtime(true) * 1000);
$response = \pms\helper\fetch\Client::fromEnvelope($envelope)
    ->addOptions(CURLINFO_HEADER_OUT, true)
    ->addOptions(CURLOPT_HEADER, true)
    ->execute();
$record = $task->httpFromEnvelope('request', $envelope, $response, $start);
```

缓冲请求从传输结果读取实际请求头、状态、响应头和正文。URL 自带的查询参数与信封的 query 合并，重复键保留多个值。GET 没有正文时 body 为 null。流式调用通过 `HttpCapture::appendHeader()` 收集响应头，使用 `responseHeaders` 和 `streamBody` 传入响应头和已读取的正文或媒体摘要。无响应时传入 null 和捕获到的异常，`$task->failure($error)` 可以补充完整异常链。

## 进程日志

进程启动时由宿主生成一次雪花字符串 process_id。生命周期记录使用该标识作为 trace_id，任务执行中的进程输出沿用任务会话，并在 payload 中携带 process_id。

```php
$process = new Session('server', 'notify-send-queue-worker', $processId);
$started = $process->process('started', ['process_id' => $processId, 'pid' => getmypid()]);
$output = $task->process('output', ['process_id' => $processId, 'text' => $line]);
```

process 的参数顺序与 worker 相同，数据内容由调用方定义。

## 内容处理

构建器对日志副本递归处理媒体 Data URI、b64_json、b64、image_base64、audio_base64、video_base64、带媒体 MIME 的 data 和文件载体 files[].content。替换内容为 _omitted 与编码长度 length。原始 JSON body 仅在命中清理规则时重新编码。普通 URL、签名、回调密文按原值保留。

`httpFromEnvelope` 支持调用方通过 `redact` 指定 headers、query 及响应 JSON 字符串字段 response 的脱敏名单。二进制请求记录字节数和摘要，本地文件保留槽位。所有处理仅影响日志副本。

## 本地验证

```sh
composer validate --strict
composer install
php -d zend.assertions=1 -d assert.exception=1 tests/envelope.php
```
