<?php

declare(strict_types=1);

namespace pms\helper\log;

use InvalidArgumentException;
use pms\helper\fetch\Envelope;
use pms\helper\fetch\Response;
use Throwable;

/** 单次业务执行的记录构建器，无全局可变上下文。 */
final readonly class Session
{
    /** 服务和来源在当前会话对象内保持一致。 */
    public function __construct(
        public string $service,
        public string $source,
        public string $traceId,
    ) {
        if (trim($service) === '' || trim($source) === '' || !preg_match('/^[1-9][0-9]{0,18}$/D', $traceId)) {
            throw new InvalidArgumentException('日志来源及会话标识无效');
        }
    }

    /** 按接收协议组装一批或多批提交参数。调用方负责选择服务与投递。 */
    public static function batches(array $records, string $gateway): \Generator
    {
        foreach (array_chunk($records, 500) as $batch) {
            foreach ($batch as $index => $record) {
                $batch[$index] = ['gateway' => $gateway] + $record;
            }
            yield ['records' => $batch];
        }
    }

    /** 构建事件，自定义数据位于 payload。 */
    public function event(string $key, mixed $data, string $message = '', string $level = 'info', ?int $time = null): array
    {
        return $this->record('event', $key, $data, $message, $level, 0, $time);
    }

    /** 构建 Worker 执行记录，业务数据包含任务输入、输出及执行状态。 */
    public function worker(string $key, array $data, int $duration = 0, string $message = '', string $level = 'info', ?int $time = null): array
    {
        return $this->record('worker', $key, $data, $message, $level, $duration, $time);
    }

    /** 构建进程生命周期、终端输出及异常记录。 */
    public function process(string $key, array $data, int $duration = 0, string $message = '', string $level = 'info', ?int $time = null): array
    {
        return $this->record('process', $key, $data, $message, $level, $duration, $time);
    }

    /** 从实际发送的请求信封和传输结果构建日志。 */
    public function httpFromEnvelope(string $key, Envelope $envelope, ?Response $response, int $start,
        ?Throwable $failure = null, array $responseHeaders = [], bool $failed = false,
        array $redact = [], string|array|null $streamBody = null): array
    {
        $status = (int)$response?->getInfo(CURLINFO_HTTP_CODE);
        $error = $failure?->getMessage() ?? ($response?->getErrno() ? $response->getError() : null);
        $request = HttpCapture::request($envelope, $response, $redact);
        $reply = $status ? [
            'status' => $status,
            'headers' => $responseHeaders ?: HttpCapture::responseHeaders($response),
            'body' => HttpCapture::responseBody($streamBody ?? $response->getBody(), $redact),
        ] : null;
        $url = $envelope->request['url'];
        return $this->httpClient($key, $envelope->request['method'], substr($url, 0, strcspn($url, '?#')),
            $request, $reply, max(0, (int)floor(microtime(true) * 1000) - $start),
            level: $failed || $error !== null || $status < 200 || $status >= 300 ? 'error' : 'info',
            time: $start, error: $error);
    }

    /** 展开异常及其原始原因，供事件、任务和进程记录共用。 */
    public static function exception(Throwable $error): array
    {
        $data = [
            'exception' => $error::class, 'code' => $error->getCode(), 'message' => $error->getMessage(),
            'file' => $error->getFile(), 'line' => $error->getLine(), 'trace' => $error->getTraceAsString(),
        ];
        if ($error->getPrevious() !== null) {
            $data['previous'] = self::exception($error->getPrevious());
        }
        return $data;
    }

    public function failure(Throwable $error, array $context = [], string $key = 'failed'): array
    {
        return $this->event($key, self::exception($error) + $context, $error->getMessage(), 'error');
    }

    /** 构建主动请求，连接失败时 response 可传 null。 */
    public function httpClient(string $key, string $method, string $url, array $request, ?array $response,
        int $duration = 0, string $message = '', string $level = 'info', ?int $time = null, ?string $error = null): array
    {
        $request += ['headers' => [], 'query' => [], 'body' => null];
        if ($response !== null) {
            $response += ['headers' => [], 'body' => null];
        }
        $payload = compact('method', 'url', 'request', 'response', 'error');
        return $this->record('http_client', $key, $payload, $message, $level, $duration, $time);
    }

    /** 构建接收请求，ip 为客户端地址。 */
    public function httpServer(string $key, string $ip, string $method, string $url, array $request, array $response,
        int $duration = 0, string $message = '', string $level = 'info', ?int $time = null): array
    {
        $request += ['headers' => [], 'query' => [], 'body' => null];
        $response += ['headers' => [], 'body' => null];
        $payload = compact('ip', 'method', 'url', 'request', 'response');
        return $this->record('http_server', $key, $payload, $message, $level, $duration, $time);
    }

    /** 冻结发生时间并清理日志副本。 */
    private function record(string $type, string $key, mixed $data, string $message, string $level, int $duration, ?int $time): array
    {
        if (trim($key) === '' || trim($level) === '' || $duration < 0) {
            throw new InvalidArgumentException('业务键、日志级别及耗时无效');
        }
        return [
            'trace_id' => $this->traceId,
            'service' => $this->service,
            'source' => $this->source,
            'type' => $type,
            'key' => $key,
            'level' => $level,
            'time' => $time ?? (int) floor(microtime(true) * 1000),
            'duration' => $duration,
            'message' => $message,
            'payload' => Payload::clean($data),
        ];
    }
}
