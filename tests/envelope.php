<?php

declare(strict_types=1);

use pms\helper\log\Session;

require __DIR__ . '/../src/pms/helper/log/Session.php';
require __DIR__ . '/../src/pms/helper/log/Payload.php';

if ((int) ini_get('zend.assertions') !== 1) {
    throw new RuntimeException('请启用 zend.assertions=1');
}

$session = new Session('server', 'image_worker', '123456789123456789');
$body = [
    'data' => [['b64_json' => str_repeat('A', 5242880)]],
    'files' => [
        ['carrier' => 'file', 'info' => 'photo.png', 'content' => 'YWJj'],
        ['carrier' => 'url', 'info' => 'https://example.com/a.png'],
    ],
    'image' => 'data:image/png;base64,AAAA',
    'inlineData' => ['mimeType' => 'image/png', 'data' => 'AAAA'],
    'plain' => 'aGVsbG8=',
    'token' => 'fixture-token',
];
$request = [
    'headers' => [
        'Authorization' => 'Bearer token', 'Accept' => 'application/json', 'Cookie' => 'session=test',
        'X-Micro-App-Key' => 'fixture-key', 'X-Micro-App-Identity' => 'fixture-identity',
        'X-Micro-App-Caller' => 'gateway', 'X-Token-Example' => 'fixture-token',
    ],
    'query' => ['access_token' => 'token'],
    'body' => '{ "ciphertext": "aGVsbG8=", "signature": "sign", "password": "fixture" }',
];
$response = ['status' => 200, 'body' => $body];
$out = $session->httpClient('generate', 'POST', 'https://example.com/?key=test', $request, $response);
$copy = $out['payload']['response']['body'];
assert($copy['data'][0]['b64_json']['length'] === 5242880);
assert($copy['files'][0]['content']['_omitted'] === 'base64');
assert($copy['files'][1] === $body['files'][1]);
assert($copy['image']['_omitted'] === 'base64');
assert($copy['inlineData']['data']['_omitted'] === 'base64');
assert($copy['plain'] === $body['plain']);
assert($out['payload']['request'] === $request);
assert($out['payload']['url'] === 'https://example.com/?key=test');
assert($copy['token'] === $body['token']);
assert(strlen($response['body']['data'][0]['b64_json']) === 5242880);
assert(strlen(json_encode($out, JSON_THROW_ON_ERROR)) < 2048);
$response['body'] = json_encode($body, JSON_THROW_ON_ERROR);
$in = $session->httpServer('callback', '127.0.0.1', 'POST', '/notify', $request, $response);
assert(json_decode($in['payload']['response']['body'], true, flags: JSON_THROW_ON_ERROR) === $copy);
assert($in['payload']['request'] === $request);
$fields = [
    'signature' => 'aGVsbG8=', 'api_key' => 'fixture', 'state' => 'test', 'app_auth_code' => 'code',
    'headers' => ["Authorization: Bearer test", "Set-Cookie: session=test"],
    'url' => 'https://example.test/?access_token=test&api_key=value&token=test',
    'nested' => ['refresh_token' => 'sample', 'client_secret' => 'example'],
];
$event = $session->event('verified', $fields);
$worker = $session->worker('generate', $fields);
assert($event['payload'] === $fields && $worker['payload'] === $fields);
$process = $session->process('error', $fields, 25, '进程异常', 'error', 1700000000000);
assert($process['type'] === 'process' && $process['key'] === 'error');
assert($process['duration'] === 25 && $process['time'] === 1700000000000);
assert($process['level'] === 'error' && $process['message'] === '进程异常');
assert($process['payload'] === $fields);
foreach ([$out, $in, $event, $worker, $process] as $record) {
    assert($record['trace_id'] === $session->traceId);
    assert(!array_key_exists('log_id', $record) && !array_key_exists('parent_id', $record));
}
echo "日志信封、平级会话、媒体处理与原文保留测试通过\n";
