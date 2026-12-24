<?php

declare(strict_types=1);

namespace pms\helper\log;

use JsonException;
use JsonSerializable;

/** 清理结构化数据和原始 JSON 报文中的凭据及媒体内容。 */
final class Payload
{
    private const SECRET = [
        'authorization', 'proxy-authorization', 'cookie', 'set-cookie', 'x-api-key',
        'x-micro-app-key', 'x-micro-app-identity', 'x-token', 'api_key', 'access_token',
        'refresh_token', 'api-key', 'x-auth-token', 'token', 'password', 'private_key', 'client_secret',
    ];

    /** 保留原始报文的字节表示，只有命中清理规则时重新序列化。 */
    public static function clean(mixed $value, string $field = '', int $depth = 0): mixed
    {
        if ($depth > 100) {
            throw new \InvalidArgumentException('日志嵌套层级过深');
        }
        if (in_array($field, self::SECRET, true)) {
            return '[redacted]';
        }
        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }
        if ($value instanceof JsonSerializable) {
            $value = $value->jsonSerialize();
        }
        if (is_array($value) || is_object($value)) {
            $copy = [];
            $fields = (array) $value;
            $mime = $fields['mimeType'] ?? $fields['mime_type'] ?? $fields['mime'] ?? '';
            foreach ($value as $key => $item) {
                $name = is_int($key) ? $field : strtolower((string) $key);
                if (($name === 'data' && is_string($mime) && preg_match('~^(image|audio|video)/~i', $mime))
                    || ($name === 'content' && $field === 'files' && ($fields['carrier'] ?? '') === 'file')) {
                    $name = 'b64_json';
                }
                $copy[$key] = self::clean($item, $name, $depth + 1);
            }
            return is_object($value) ? (object) $copy : $copy;
        }
        if (!is_string($value)) {
            return $value;
        }
        if (preg_match('~^data:(?:image|audio|video|application/octet-stream)[^,]*;base64,~i', $value)
            || (in_array($field, ['b64_json', 'b64', 'image_base64', 'audio_base64', 'video_base64'], true)
                && $value !== '' && !str_contains($value, '://'))) {
            return ['_omitted' => 'base64', 'length' => strlen($value)];
        }
        if ($field === 'url') {
            return preg_replace('~([?&](?:api_key|access_token|token|key)=)[^&#]*~i', '$1[redacted]', $value);
        }
        if ($field === 'headers') {
            return preg_replace_callback('/^([^:\r\n]+):[^\r\n]*/m', static function (array $match): string {
                return in_array(strtolower(trim($match[1])), self::SECRET, true)
                    ? $match[1] . ': [redacted]' : $match[0];
            }, $value);
        }
        if (($field === 'body' || $field === '') && preg_match('/^\s*[{\[]/', $value)) {
            try {
                $decoded = json_decode($value, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            } catch (JsonException) {
                return $value;
            }
            $clean = self::clean($decoded, '', $depth + 1);
            if (json_encode($clean, JSON_THROW_ON_ERROR) !== json_encode($decoded, JSON_THROW_ON_ERROR)) {
                return json_encode($clean, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
        return $value;
    }
}
