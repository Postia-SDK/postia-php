<?php

declare(strict_types=1);

namespace Postia;

use InvalidArgumentException;
use JsonException;

/**
 * Official PHP client for the Postia API.
 */
final class Client
{
    public const DEFAULT_BASE_URL = 'https://pub.postia.app';
    public const DEFAULT_TIMEOUT_SECONDS = 30;
    public const DEFAULT_USER_AGENT = 'postia-php/1.2.0';
    public const DEFAULT_WEBHOOK_TOLERANCE_SECONDS = 300;

    private string $apiKey;
    private string $baseUrl;
    private int $timeoutSeconds;
    private string $userAgent;
    /** @var array<string, string> */
    private array $lastResponseHeaders = [];

    public function __construct(
        string $apiKey,
        string $baseUrl = self::DEFAULT_BASE_URL,
        int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        string $userAgent = self::DEFAULT_USER_AGENT,
    ) {
        $trimmedBase = rtrim(trim($baseUrl), '/');
        $this->apiKey = $apiKey;
        $this->baseUrl = $trimmedBase !== '' ? $trimmedBase : self::DEFAULT_BASE_URL;
        $this->timeoutSeconds = $timeoutSeconds > 0 ? $timeoutSeconds : self::DEFAULT_TIMEOUT_SECONDS;
        $this->userAgent = trim($userAgent) !== '' ? $userAgent : self::DEFAULT_USER_AGENT;
    }

    /**
     * Returns lowercased headers from the most recent HTTP response.
     *
     * @return array<string, string>
     */
    public function getLastResponseHeaders(): array
    {
        return $this->lastResponseHeaders;
    }

    /**
     * Returns rate-limit and request metadata from the most recent HTTP response.
     *
     * @return array{limit: ?int, remaining: ?int, reset: ?int, request_id: ?string, idempotent_replayed: bool}
     */
    public function getLastResponseMeta(): array
    {
        return [
            'limit' => isset($this->lastResponseHeaders['ratelimit-limit'])
                ? (int) $this->lastResponseHeaders['ratelimit-limit']
                : null,
            'remaining' => isset($this->lastResponseHeaders['ratelimit-remaining'])
                ? (int) $this->lastResponseHeaders['ratelimit-remaining']
                : null,
            'reset' => isset($this->lastResponseHeaders['ratelimit-reset'])
                ? (int) $this->lastResponseHeaders['ratelimit-reset']
                : null,
            'request_id' => $this->lastResponseHeaders['x-request-id'] ?? null,
            'idempotent_replayed' => ($this->lastResponseHeaders['idempotent-replayed'] ?? '') === 'true',
        ];
    }

    /**
     * Operation: getMe (GET /v1/me)
     *
     * @return array<string, mixed>
     */
    public function getMe(): array
    {
        return $this->request('GET', '/v1/me');
    }

    /**
     * Operation: listChannels (GET /v1/channels)
     *
     * @return array<string, mixed>
     */
    public function listChannels(): array
    {
        return $this->request('GET', '/v1/channels');
    }

    /**
     * Operation: listPosts (GET /v1/posts)
     *
     * @param array{limit?: int, cursor?: string, status?: string, q?: string} $params
     * @return array<string, mixed>
     */
    public function listPosts(array $params = []): array
    {
        $query = $this->filterQueryParams($params, ['limit', 'cursor', 'status', 'q']);
        return $this->request('GET', '/v1/posts', $query);
    }

    /**
     * Operation: createPost (POST /v1/posts)
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function createPost(array $payload, ?string $idempotencyKey = null): array
    {
        return $this->request('POST', '/v1/posts', [], $payload, $idempotencyKey);
    }

    /**
     * Operation: getPost (GET /v1/posts/{post_id})
     *
     * @return array<string, mixed>
     */
    public function getPost(string $postId): array
    {
        $this->requireId('post_id', $postId);
        return $this->request('GET', '/v1/posts/' . rawurlencode($postId));
    }

    /**
     * Operation: updatePost (PATCH /v1/posts/{post_id})
     *
     * Omitted keys keep their existing values; explicit null clears nullable fields
     * such as title, signature_id, watermark_id, folder_id, cross_post, and repeat.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function updatePost(string $postId, array $payload, ?string $idempotencyKey = null): array
    {
        $this->requireId('post_id', $postId);
        return $this->request('PATCH', '/v1/posts/' . rawurlencode($postId), [], $payload, $idempotencyKey);
    }

    /**
     * Operation: deletePost (DELETE /v1/posts/{post_id})
     *
     * @return array<string, mixed>
     */
    public function deletePost(string $postId): array
    {
        $this->requireId('post_id', $postId);
        return $this->request('DELETE', '/v1/posts/' . rawurlencode($postId));
    }

    /**
     * Operation: publishPost (POST /v1/posts/{post_id}/publish)
     *
     * @return array<string, mixed>
     */
    public function publishPost(string $postId, ?string $idempotencyKey = null): array
    {
        $this->requireId('post_id', $postId);
        return $this->request('POST', '/v1/posts/' . rawurlencode($postId) . '/publish', [], null, $idempotencyKey);
    }

    /**
     * Operation: schedulePost (POST /v1/posts/{post_id}/schedule)
     *
     * @return array<string, mixed>
     */
    public function schedulePost(string $postId, string $scheduleAt, ?string $idempotencyKey = null): array
    {
        $this->requireId('post_id', $postId);
        return $this->request(
            'POST',
            '/v1/posts/' . rawurlencode($postId) . '/schedule',
            [],
            ['schedule_at' => $scheduleAt],
            $idempotencyKey,
        );
    }

    /**
     * Operation: startUpload (POST /v1/media/uploads)
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function startUpload(array $payload, ?string $idempotencyKey = null): array
    {
        return $this->request('POST', '/v1/media/uploads', [], $payload, $idempotencyKey);
    }

    /**
     * Operation: completeUpload (POST /v1/media/uploads/{upload_id}/complete)
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function completeUpload(string $uploadId, array $payload, ?string $idempotencyKey = null): array
    {
        $this->requireId('upload_id', $uploadId);
        return $this->request(
            'POST',
            '/v1/media/uploads/' . rawurlencode($uploadId) . '/complete',
            [],
            $payload,
            $idempotencyKey,
        );
    }

    /**
     * Operation: addMediaFromUrl (POST /v1/media/from_url)
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function addMediaFromUrl(array $payload, ?string $idempotencyKey = null): array
    {
        return $this->request('POST', '/v1/media/from_url', [], $payload, $idempotencyKey);
    }

    /**
     * Operation: getAnalytics (GET /v1/analytics)
     *
     * Filter by period (`from`/`to`: ISO 8601 string or DateTimeInterface;
     * `from` overrides `days`), by network and by channel. Arrays are sent
     * comma-separated.
     *
     * Returns `publishing`, `audience` and `posts`: views, reach, likes, comments,
     * shares, saves and clicks, null when the network does not give a number.
     *
     * @param array{days?: int, channel_id?: string|list<string>, network?: string|list<string>, from?: string|\DateTimeInterface, to?: string|\DateTimeInterface} $params
     * @return array<string, mixed>
     */
    public function getAnalytics(array $params = []): array
    {
        foreach (['channel_id', 'network'] as $k) {
            if (isset($params[$k]) && is_array($params[$k])) {
                $params[$k] = implode(',', $params[$k]);
            }
        }
        foreach (['from', 'to'] as $k) {
            if (isset($params[$k]) && $params[$k] instanceof \DateTimeInterface) {
                $params[$k] = $params[$k]->format(\DateTimeInterface::ATOM);
            }
        }
        $query = $this->filterQueryParams($params, ['days', 'channel_id', 'network', 'from', 'to']);
        return $this->request('GET', '/v1/analytics', $query);
    }

    /**
     * Operation: listWebhooks (GET /v1/webhooks)
     *
     * @return array<string, mixed>
     */
    public function listWebhooks(): array
    {
        return $this->request('GET', '/v1/webhooks');
    }

    /**
     * Operation: createWebhook (POST /v1/webhooks)
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function createWebhook(array $payload, ?string $idempotencyKey = null): array
    {
        return $this->request('POST', '/v1/webhooks', [], $payload, $idempotencyKey);
    }

    /**
     * Operation: getWebhook (GET /v1/webhooks/{webhook_id})
     *
     * @return array<string, mixed>
     */
    public function getWebhook(string $webhookId): array
    {
        $this->requireId('webhook_id', $webhookId);
        return $this->request('GET', '/v1/webhooks/' . rawurlencode($webhookId));
    }

    /**
     * Operation: updateWebhook (PATCH /v1/webhooks/{webhook_id})
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function updateWebhook(string $webhookId, array $payload, ?string $idempotencyKey = null): array
    {
        $this->requireId('webhook_id', $webhookId);
        return $this->request('PATCH', '/v1/webhooks/' . rawurlencode($webhookId), [], $payload, $idempotencyKey);
    }

    /**
     * Operation: deleteWebhook (DELETE /v1/webhooks/{webhook_id})
     *
     * @return array<string, mixed>
     */
    public function deleteWebhook(string $webhookId): array
    {
        $this->requireId('webhook_id', $webhookId);
        return $this->request('DELETE', '/v1/webhooks/' . rawurlencode($webhookId));
    }

    /**
     * Operation: rotateWebhookSecret (POST /v1/webhooks/{webhook_id}/rotate_secret)
     *
     * @return array<string, mixed>
     */
    public function rotateWebhookSecret(string $webhookId, ?string $idempotencyKey = null): array
    {
        $this->requireId('webhook_id', $webhookId);
        return $this->request(
            'POST',
            '/v1/webhooks/' . rawurlencode($webhookId) . '/rotate_secret',
            [],
            null,
            $idempotencyKey,
        );
    }

    /**
     * Operation: testWebhook (POST /v1/webhooks/{webhook_id}/test)
     *
     * @return array<string, mixed>
     */
    public function testWebhook(string $webhookId, ?string $idempotencyKey = null): array
    {
        $this->requireId('webhook_id', $webhookId);
        return $this->request(
            'POST',
            '/v1/webhooks/' . rawurlencode($webhookId) . '/test',
            [],
            null,
            $idempotencyKey,
        );
    }

    /**
     * Operation: listWebhookDeliveries (GET /v1/webhooks/{webhook_id}/deliveries)
     *
     * @param array{limit?: int, cursor?: string} $params
     * @return array<string, mixed>
     */
    public function listWebhookDeliveries(string $webhookId, array $params = []): array
    {
        $this->requireId('webhook_id', $webhookId);
        $query = $this->filterQueryParams($params, ['limit', 'cursor']);
        return $this->request('GET', '/v1/webhooks/' . rawurlencode($webhookId) . '/deliveries', $query);
    }

    /**
     * Operation: redeliverWebhook (POST /v1/webhooks/{webhook_id}/deliveries/{delivery_id}/redeliver)
     *
     * @return array<string, mixed>
     */
    public function redeliverWebhook(string $webhookId, string $deliveryId, ?string $idempotencyKey = null): array
    {
        $this->requireId('webhook_id', $webhookId);
        $this->requireId('delivery_id', $deliveryId);
        return $this->request(
            'POST',
            '/v1/webhooks/' . rawurlencode($webhookId) . '/deliveries/' . rawurlencode($deliveryId) . '/redeliver',
            [],
            null,
            $idempotencyKey,
        );
    }

    /**
     * Verifies a Postia-Signature header against the raw webhook request body and whsec_... secret.
     * Pass $toleranceSeconds <= 0 to skip timestamp age checks.
     */
    public static function verifyWebhookSignature(
        string $payload,
        string $signatureHeader,
        string $secret,
        int $toleranceSeconds = self::DEFAULT_WEBHOOK_TOLERANCE_SECONDS,
        ?int $now = null,
    ): bool {
        if ($secret === '' || trim($signatureHeader) === '') {
            return false;
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $signatureHeader) as $part) {
            $kv = explode('=', trim($part), 2);
            if (count($kv) !== 2) {
                continue;
            }
            $k = trim($kv[0]);
            $v = trim($kv[1]);
            if ($k === 't') {
                $timestamp = $v;
            } elseif ($k === 'v1' && $v !== '') {
                $signatures[] = $v;
            }
        }

        if ($timestamp === null || !ctype_digit($timestamp) || $signatures === []) {
            return false;
        }

        if ($toleranceSeconds > 0) {
            $currentTime = $now ?? time();
            if (abs($currentTime - (int) $timestamp) > $toleranceSeconds) {
                return false;
            }
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
        foreach ($signatures as $sig) {
            if (hash_equals($expected, strtolower($sig))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function request(
        string $method,
        string $path,
        array $query = [],
        ?array $body = null,
        ?string $idempotencyKey = null,
    ): array {
        $url = $this->baseUrl . $path;
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $headers = [
            'Accept: application/json, application/problem+json',
            'User-Agent: ' . $this->userAgent,
        ];
        if ($this->apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->apiKey;
        }
        if ($idempotencyKey !== null && $idempotencyKey !== '' && ($method === 'POST' || $method === 'PATCH')) {
            $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
        }

        $encodedBody = null;
        if ($body !== null) {
            try {
                $encodedBody = $body === [] ? '{}' : json_encode($body, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new PostiaException(0, 'Failed to encode request JSON: ' . $e->getMessage(), previous: $e);
            }
            $headers[] = 'Content-Type: application/json';
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new PostiaException(0, 'Failed to initialize cURL handle');
        }

        $responseHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeoutSeconds),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$responseHeaders): int {
                $len = strlen($headerLine);
                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2) {
                    $name = strtolower(trim($parts[0]));
                    $value = trim($parts[1]);
                    $responseHeaders[$name] = $value;
                }
                return $len;
            },
        ]);

        if ($encodedBody !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $encodedBody);
        } elseif ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, '');
        }

        $rawResponse = curl_exec($ch);
        if ($rawResponse === false) {
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            throw new PostiaException(0, sprintf('HTTP transport error (%d): %s', $errno, $error));
        }

        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $this->lastResponseHeaders = $responseHeaders;

        if ($status >= 400) {
            throw PostiaException::fromResponse($status, (string) $rawResponse, $responseHeaders);
        }

        if ($rawResponse === '') {
            return [];
        }

        try {
            $decoded = json_decode((string) $rawResponse, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new PostiaException(
                $status,
                'Failed to decode API response JSON: ' . $e->getMessage(),
                requestId: $responseHeaders['x-request-id'] ?? null,
                rawBody: (string) $rawResponse,
                previous: $e,
            );
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $params
     * @param array<int, string> $allowedKeys
     * @return array<string, mixed>
     */
    private function filterQueryParams(array $params, array $allowedKeys): array
    {
        $filtered = [];
        foreach ($allowedKeys as $key) {
            if (array_key_exists($key, $params) && $params[$key] !== null && $params[$key] !== '') {
                $filtered[$key] = $params[$key];
            }
        }
        return $filtered;
    }

    private function requireId(string $name, string $value): void
    {
        if (trim($value) === '') {
            throw new InvalidArgumentException(sprintf('Postia %s must not be empty.', $name));
        }
    }
}
