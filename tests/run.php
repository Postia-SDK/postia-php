<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/PostiaException.php';
require_once __DIR__ . '/../src/Client.php';

use Postia\Client;
use Postia\PostiaException;

// Start a local PHP built-in mock server to test real ext-curl HTTP requests end-to-end.
$routerFile = tempnam(sys_get_temp_dir(), 'postia_mock_');
$logFile = tempnam(sys_get_temp_dir(), 'postia_log_');
file_put_contents($routerFile, <<<'PHP'
<?php
$logFile = getenv('POSTIA_TEST_LOG');
$method = $_SERVER['REQUEST_METHOD'];
$uri = $_SERVER['REQUEST_URI'];
$path = parse_url($uri, PHP_URL_PATH);
$query = [];
parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
$body = file_get_contents('php://input');
$headers = [];
foreach ($_SERVER as $k => $v) {
    if (str_starts_with($k, 'HTTP_')) {
        $name = strtolower(str_replace('_', '-', substr($k, 5)));
        $headers[$name] = $v;
    }
}
file_put_contents($logFile, json_encode([
    'method' => $method,
    'path' => $path,
    'query' => $query,
    'headers' => $headers,
    'body' => $body,
]) . "\n", FILE_APPEND);

header('X-Request-Id: req_mock_123');
header('RateLimit-Limit: 5');
header('RateLimit-Remaining: 4');
header('RateLimit-Reset: 1');

if ($path === '/v1/error-problem') {
    http_response_code(400);
    header('Content-Type: application/problem+json');
    header('Retry-After: 12');
    echo json_encode([
        'type' => 'https://developers.postia.app/errors/validation_failed',
        'title' => 'The request has invalid fields',
        'status' => 400,
        'detail' => 'One or more fields failed validation',
        'request_id' => 'req_val_999',
        'errors' => [['field' => 'text', 'message' => 'Must be at most 100000 characters']],
    ]);
    exit;
}

header('Content-Type: application/json');

if ($method === 'GET' && $path === '/v1/me') {
    echo json_encode([
        'account' => ['id' => 'acc_1', 'status' => 'active'],
        'key' => ['prefix' => 'pst_test_1', 'mode' => 'test', 'scopes' => ['posts:read'], 'expires_at' => null],
        'limits' => ['requests_per_second' => 5],
        'credits' => 20,
    ]);
} elseif ($method === 'GET' && $path === '/v1/channels') {
    echo json_encode(['data' => [['channel_id' => 'ch_1', 'network' => 'telegram', 'title' => 'News', 'active' => true]]]);
} elseif ($method === 'GET' && $path === '/v1/posts') {
    echo json_encode(['data' => [], 'total' => 0, 'next_cursor' => null]);
} elseif ($method === 'POST' && $path === '/v1/posts') {
    if (($headers['idempotency-key'] ?? '') === 'trigger-problem') {
        http_response_code(422);
        header('Content-Type: application/problem+json');
        echo json_encode([
            'type' => 'https://developers.postia.app/errors/idempotency_key_reused',
            'title' => 'Idempotency key reused with different payload',
            'status' => 422,
            'request_id' => 'req_idem_422',
            'errors' => [['field' => 'text', 'message' => 'Mismatch']],
        ]);
        exit;
    }
    http_response_code(201);
    echo json_encode(['post_id' => 'p1', 'status' => 'draft', 'text' => 'Hello']);
} elseif ($method === 'GET' && $path === '/v1/posts/p1') {
    echo json_encode(['post_id' => 'p1', 'status' => 'draft']);
} elseif ($method === 'PATCH' && $path === '/v1/posts/p1') {
    echo json_encode(['post_id' => 'p1', 'status' => 'draft', 'received_body' => $body]);
} elseif ($method === 'DELETE' && $path === '/v1/posts/p1') {
    echo json_encode(['deleted' => true]);
} elseif ($method === 'POST' && $path === '/v1/posts/p1/publish') {
    echo json_encode(['post_id' => 'p1', 'status' => 'publishing']);
} elseif ($method === 'POST' && $path === '/v1/posts/p1/schedule') {
    echo json_encode(['post_id' => 'p1', 'status' => 'scheduled']);
} elseif ($method === 'POST' && $path === '/v1/media/uploads') {
    http_response_code(201);
    echo json_encode(['upload_id' => 'up1', 'upload_url' => 'https://upload.example/1', 'method' => 'PUT', 'expires_in_seconds' => 900]);
} elseif ($method === 'POST' && $path === '/v1/media/uploads/up1/complete') {
    echo json_encode(['post_id' => 'p1', 'status' => 'draft']);
} elseif ($method === 'POST' && $path === '/v1/media/from_url') {
    echo json_encode(['post_id' => 'p1', 'status' => 'draft']);
} elseif ($method === 'GET' && $path === '/v1/analytics') {
    echo json_encode(['publishing' => ['days' => 7, 'published' => 1], 'audience' => []]);
} elseif ($method === 'GET' && $path === '/v1/webhooks') {
    echo json_encode(['data' => []]);
} elseif ($method === 'POST' && $path === '/v1/webhooks') {
    http_response_code(201);
    echo json_encode(['id' => 'wh1', 'url' => 'https://example.com/hook', 'events' => ['post.published'], 'active' => true, 'secret' => 'whsec_123']);
} elseif ($method === 'GET' && $path === '/v1/webhooks/wh1') {
    echo json_encode(['id' => 'wh1', 'url' => 'https://example.com/hook', 'events' => ['post.published'], 'active' => true]);
} elseif ($method === 'PATCH' && $path === '/v1/webhooks/wh1') {
    echo json_encode(['id' => 'wh1', 'url' => 'https://example.com/hook', 'events' => ['post.published'], 'active' => true]);
} elseif ($method === 'DELETE' && $path === '/v1/webhooks/wh1') {
    echo json_encode(['deleted' => true]);
} elseif ($method === 'POST' && $path === '/v1/webhooks/wh1/rotate_secret') {
    echo json_encode(['id' => 'wh1', 'secret' => 'whsec_new']);
} elseif ($method === 'POST' && $path === '/v1/webhooks/wh1/test') {
    http_response_code(202);
    echo json_encode(['id' => 'del1', 'type' => 'ping', 'status' => 'pending']);
} elseif ($method === 'GET' && $path === '/v1/webhooks/wh1/deliveries') {
    echo json_encode(['data' => [], 'next_cursor' => null]);
} elseif ($method === 'POST' && $path === '/v1/webhooks/wh1/deliveries/del1/redeliver') {
    http_response_code(202);
    echo json_encode(['id' => 'del2', 'type' => 'post.published', 'status' => 'pending']);
} else {
    http_response_code(404);
    echo json_encode(['title' => 'Not Found', 'status' => 404]);
}
PHP
);

$port = 18923;
$cmd = sprintf(
    'POSTIA_TEST_LOG=%s php -S 127.0.0.1:%d %s >/dev/null 2>&1 & echo $!',
    escapeshellarg($logFile),
    $port,
    escapeshellarg($routerFile),
);
$pid = (int) trim((string) shell_exec($cmd));
register_shutdown_function(static function () use ($pid, $routerFile, $logFile): void {
    if ($pid > 0) {
        exec('kill ' . $pid . ' 2>/dev/null');
    }
    @unlink($routerFile);
    @unlink($logFile);
});

// Wait for mock server readiness
$ready = false;
for ($i = 0; $i < 30; $i++) {
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($fp !== false) {
        fclose($fp);
        $ready = true;
        break;
    }
    usleep(50_000);
}
if (!$ready) {
    fwrite(STDERR, "Mock server failed to start\n");
    exit(1);
}

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "ASSERTION FAILED: $msg\n");
        exit(1);
    }
}

$client = new Client('pst_test_secret', "http://127.0.0.1:$port/");

// 1-22 endpoints
$me = $client->getMe();
assertTrue($me['credits'] === 20, 'getMe credits');
$meta = $client->getLastResponseMeta();
assertTrue($meta['limit'] === 5 && $meta['request_id'] === 'req_mock_123', 'response meta');

$channels = $client->listChannels();
assertTrue($channels['data'][0]['channel_id'] === 'ch_1', 'listChannels');

$posts = $client->listPosts(['limit' => 10, 'status' => 'draft', 'q' => 'hello']);
assertTrue($posts['total'] === 0, 'listPosts');

$created = $client->createPost(['text' => 'Hello'], 'idem-create-1');
assertTrue($created['post_id'] === 'p1', 'createPost');

$fetched = $client->getPost('p1');
assertTrue($fetched['post_id'] === 'p1', 'getPost');

// Ensure explicit null in PATCH is preserved as JSON null
$updated = $client->updatePost('p1', ['text' => 'New', 'title' => null], 'idem-update-1');
$decodedSent = json_decode($updated['received_body'], true);
assertTrue(array_key_exists('title', $decodedSent) && $decodedSent['title'] === null, 'updatePost preserves null');

$deleted = $client->deletePost('p1');
assertTrue($deleted['deleted'] === true, 'deletePost');

$published = $client->publishPost('p1', 'idem-pub-1');
assertTrue($published['status'] === 'publishing', 'publishPost');

$scheduled = $client->schedulePost('p1', '2026-12-24T09:00:00Z', 'idem-sched-1');
assertTrue($scheduled['status'] === 'scheduled', 'schedulePost');

$upload = $client->startUpload(['post_id' => 'p1', 'file_name' => 'a.jpg'], 'idem-up-1');
assertTrue($upload['upload_id'] === 'up1', 'startUpload');

$completed = $client->completeUpload('up1', ['post_id' => 'p1', 'alt' => null], 'idem-comp-1');
assertTrue($completed['post_id'] === 'p1', 'completeUpload');

$fromUrl = $client->addMediaFromUrl(['post_id' => 'p1', 'url' => 'https://example.com/a.jpg'], 'idem-url-1');
assertTrue($fromUrl['post_id'] === 'p1', 'addMediaFromUrl');

$analytics = $client->getAnalytics(['days' => 7, 'channel_id' => 'ch_1']);
assertTrue($analytics['publishing']['days'] === 7, 'getAnalytics');

$webhooks = $client->listWebhooks();
assertTrue($webhooks['data'] === [], 'listWebhooks');

$wh = $client->createWebhook(['url' => 'https://example.com/hook', 'events' => ['post.published']], 'idem-wh-1');
assertTrue($wh['secret'] === 'whsec_123', 'createWebhook');

$whGet = $client->getWebhook('wh1');
assertTrue($whGet['id'] === 'wh1', 'getWebhook');

$whUpd = $client->updateWebhook('wh1', ['active' => true], 'idem-wh-upd-1');
assertTrue($whUpd['active'] === true, 'updateWebhook');

$whDel = $client->deleteWebhook('wh1');
assertTrue($whDel['deleted'] === true, 'deleteWebhook');

$whRot = $client->rotateWebhookSecret('wh1', 'idem-wh-rot-1');
assertTrue($whRot['secret'] === 'whsec_new', 'rotateWebhookSecret');

$whTest = $client->testWebhook('wh1', 'idem-wh-test-1');
assertTrue($whTest['type'] === 'ping', 'testWebhook');

$whDeliveries = $client->listWebhookDeliveries('wh1', ['limit' => 5]);
assertTrue($whDeliveries['next_cursor'] === null, 'listWebhookDeliveries');

$whRedeliver = $client->redeliverWebhook('wh1', 'del1', 'idem-wh-redel-1');
assertTrue($whRedeliver['id'] === 'del2', 'redeliverWebhook');

// Problem+JSON error test
$caught = false;
try {
    $client->createPost(['text' => 'bad'], 'trigger-problem');
} catch (PostiaException $e) {
    $caught = true;
    assertTrue($e->getStatus() === 422, 'problem status 422');
    assertTrue($e->getErrorCode() === 'idempotency_key_reused', 'problem error code');
    assertTrue($e->getRequestId() === 'req_idem_422', 'problem request_id');
    assertTrue(count($e->getErrors()) === 1 && $e->getErrors()[0]['field'] === 'text', 'problem field errors');
}
assertTrue($caught, 'PostiaException thrown on 422');

// Webhook signature verification test
$payload = '{"id":"evt_1","type":"post.published"}';
$ts = 1700000000;
$secret = 'whsec_test_secret';
$sig = hash_hmac('sha256', "$ts.$payload", $secret);
$header = "t=$ts,v1=$sig";
assertTrue(Client::verifyWebhookSignature($payload, $header, $secret, 300, $ts + 60), 'valid webhook sig');
assertTrue(!Client::verifyWebhookSignature($payload, $header, $secret, 300, $ts + 400), 'expired webhook sig');
assertTrue(!Client::verifyWebhookSignature($payload, $header, 'wrong', 300, $ts), 'wrong secret');

// Verify logged requests
$logs = array_map(
    static fn(string $line): array => json_decode($line, true),
    file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES),
);
assertTrue(count($logs) === 23, 'expected 23 logged HTTP requests');
assertTrue(($logs[0]['headers']['authorization'] ?? '') === 'Bearer pst_test_secret', 'Bearer token sent');
assertTrue(($logs[3]['headers']['idempotency-key'] ?? '') === 'idem-create-1', 'Idempotency-Key sent');

echo "All 22 endpoints, problem+json parsing, and webhook signature tests PASSED!\n";
