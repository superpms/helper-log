<?php

declare(strict_types=1);

namespace pms\helper\log;

use pms\helper\fetch\Envelope;
use pms\helper\fetch\Response;

/** 将请求声明与实际传输信息映射为日志副本。 */
final class HttpCapture
{
    /** 由采集端显式选择遮盖的通用鉴权头。 */
    public const AUTH_HEADERS = ['authorization', 'proxy-authorization', 'cookie'];

    public static function request(Envelope $envelope, ?Response $response, array $redact): array
    {
        $request = $envelope->request;
        $sent = (string)$response?->getInfo(CURLINFO_HEADER_OUT);
        $headers = $sent === '' ? $request['headers'] : self::headers($sent);
        $query = [];
        $raw = (string)parse_url($request['url'], PHP_URL_QUERY);
        foreach (explode('&', $raw) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $query[urldecode($key)][] = urldecode($value);
        }
        foreach ($request['query'] as $key => $values) {
            $query[$key] = [...($query[$key] ?? []), ...(array)$values];
        }
        $body = $request['body'];
        $content = match ($body['type'] ?? null) {
            'text', 'json', 'form' => $body['content'],
            'binary' => self::file($body['source']),
            'multipart' => array_map(static function (array $part): array {
                if (isset($part['source'])) {
                    $part['source'] = self::file($part['source']);
                }
                return $part;
            }, $body['parts']),
            default => null,
        };
        return [
            'headers' => self::fields($headers, $redact['headers'] ?? []),
            'query' => self::fields($query, $redact['query'] ?? []),
            'body' => $content,
        ];
    }

    /** cURL 包含重定向、中间响应时只取最后一组，保留同名响应头。 */
    public static function responseHeaders(Response $response): array
    {
        $raw = $response->getRaw();
        if (!is_string($raw) || $raw === $response->getBody()) {
            return $response->getHeaders();
        }
        $bytes = (int)$response->getInfo(CURLINFO_HEADER_SIZE);
        $blocks = explode("\r\n\r\n", rtrim(substr($raw, 0, $bytes), "\r\n"));
        return self::headers(end($blocks));
    }

    public static function responseBody(mixed $body, array $redact): mixed
    {
        if (!is_string($body)) {
            return $body;
        }
        if (!preg_match('//u', $body)) {
            return ['bytes' => strlen($body), 'sha256' => hash('sha256', $body)];
        }
        if (!empty($redact['response'])) {
            $names = array_map(static fn(string $name) => preg_quote($name, '/'), $redact['response']);
            $pattern = '/("(?:' . implode('|', $names) . ')"\s*:\s*)"(?:[^"\\\\]|\\\\.)*"/i';
            $body = preg_replace($pattern, '$1"[redacted]"', $body);
        }
        return $body;
    }

    private static function file(array $source): array
    {
        if ($source['type'] === 'local') {
            return $source;
        }
        $bytes = base64_decode($source['content'], true);
        return ['bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
    }

    private static function headers(string $block): array
    {
        $headers = [];
        foreach (array_slice(explode("\r\n", $block), 1) as $line) {
            self::appendHeader($headers, $line);
        }
        return $headers;
    }

    /** 缓冲和流式响应共用同一解析规则，遇到下一轮响应时重置。 */
    public static function appendHeader(array &$headers, string $line): int
    {
        if (str_starts_with($line, 'HTTP/')) {
            $headers = [];
        } elseif (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $name = strtolower(trim($name));
            $headers[$name] = isset($headers[$name]) ? [...(array)$headers[$name], trim($value)] : trim($value);
        }
        return strlen($line);
    }

    private static function fields(array $fields, array $redact): array
    {
        $redact = array_map('strtolower', $redact);
        foreach ($fields as $name => $values) {
            if (in_array(strtolower((string)$name), $redact, true)) {
                $fields[$name] = '[redacted]';
            } elseif (is_array($values) && count($values) === 1) {
                $fields[$name] = $values[0];
            }
        }
        return $fields;
    }
}
