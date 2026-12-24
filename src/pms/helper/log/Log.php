<?php

declare(strict_types=1);

namespace pms\helper\log;

use InvalidArgumentException;
use pms\helper\microApp\MicroAppProtocol;
use pms\helper\tools\Snowflake;

/** 日志中心客户端。 */
final readonly class Log
{
    /** 使用日志服务的内部访问地址和接入密钥。 */
    public function __construct(
        private string $baseUrl,
        private string $apiKey,
        private int $timeout = 5,
    ) {
    }

    /** 新建会话，跨进程继续执行时传入已有标识。 */
    public function session(string $service, string $source, ?string $traceId = null): Session
    {
        return new Session($service, $source, $traceId ?? (string) Snowflake::getInstance()->nextId());
    }

    /** 单条及批量共用后台接收接口，返回 SMAC 投递回执。 */
    public function submit(array ...$records): array
    {
        if (!$records || count($records) > 500) {
            throw new InvalidArgumentException('每批日志数量应为 1 至 500');
        }
        return $this->call('/v1/Log/Submit', ['records' => array_values($records)]);
    }

    /** 读取已提交任务的处理结果。 */
    public function job(string $deliveryId): array
    {
        return $this->call(MicroAppProtocol::PATH_JOB, ['delivery_id' => $deliveryId]);
    }

    /** 查询日志摘要，时间条件使用 Unix 毫秒。 */
    public function read(array $filters = []): array
    {
        return $this->call('/v1/Log/Read', $filters);
    }

    /** 读取一条记录及详细内容。 */
    public function item(string $logId): array
    {
        return $this->call('/v1/Log/Item', ['log_id' => $logId]);
    }

    /** 按产生时间读取会话，使用上一页返回的游标继续读取。 */
    public function trace(string $traceId, ?array $cursor = null, int $limit = 100): array
    {
        $input = ['trace_id' => $traceId, 'limit' => $limit];
        if ($cursor !== null) {
            $input['cursor'] = $cursor;
        }
        return $this->call('/v1/Log/Trace', $input);
    }

    /** 读取来源保留策略。 */
    public function policies(): array
    {
        return $this->call('/v1/Policy/Read', []);
    }

    /** 设置某一日志来源的保留周期与启用状态。 */
    public function savePolicy(string $service, string $source, string $type, string $key, int $days, bool $enabled = true): array
    {
        return $this->call('/v1/Policy/Save', [
            'service' => $service, 'source' => $source, 'type' => $type,
            'key' => $key, 'retention_days' => $days, 'enabled' => $enabled,
        ]);
    }

    /** 使用框架微服务协议发送并解析统一响应。 */
    private function call(string $path, array $input): array
    {
        $request = MicroAppProtocol::envelope(
            $this->baseUrl, $this->apiKey, MicroAppProtocol::CALLER_SERVER,
            'POST', $path, $input, timeout: $this->timeout,
        );
        return MicroAppProtocol::send($request, 'superpms/log');
    }
}
