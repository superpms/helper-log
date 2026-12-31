<?php

declare(strict_types=1);

namespace pms\helper\log;

use JsonException;
use JsonSerializable;

/** 省略结构化数据和原始 JSON 报文中的 Base64 媒体内容。 */
final class Payload
{
    /** 保留原始报文的字节表示，只有命中清理规则时重新序列化。 */
    public static function clean(mixed $value, string $field = '', int $depth = 0): mixed
    {
        $changed = false;
        return self::walk($value, $field, $depth, $changed);
    }

    private static function walk(mixed $value, string $field, int $depth, bool &$changed): mixed
    {
        if ($depth > 100) {
            throw new \InvalidArgumentException('日志嵌套层级过深');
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
                $copy[$key] = self::walk($item, $name, $depth + 1, $changed);
            }
            return is_object($value) ? (object) $copy : $copy;
        }
        if (!is_string($value)) {
            return $value;
        }
        if (preg_match('~^data:(?:image|audio|video|application/octet-stream)[^,]*;base64,~i', $value)
            || (in_array($field, ['b64_json', 'b64', 'image_base64', 'audio_base64', 'video_base64'], true)
                && $value !== '' && !str_contains($value, '://'))) {
            $changed = true;
            return ['_omitted' => 'base64', 'length' => strlen($value)];
        }
        if (($field === 'body' || $field === '') && preg_match('/^\s*[{\[]/', $value)) {
            try {
                $decoded = json_decode($value, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            } catch (JsonException) {
                return $value;
            }
            $bodyChanged = false;
            $clean = self::walk($decoded, '', $depth + 1, $bodyChanged);
            if ($bodyChanged) {
                $changed = true;
                return json_encode($clean, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
        return $value;
    }
}
