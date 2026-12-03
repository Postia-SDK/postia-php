<?php

declare(strict_types=1);

namespace Postia;

use RuntimeException;
use Throwable;

/**
 * Represents an error returned by the Postia API (RFC 9457 application/problem+json)
 * or a transport/decoding failure while communicating with the API.
 */
final class PostiaException extends RuntimeException
{
    private int $status;
    private ?string $problemType;
    private string $title;
    private ?string $detail;
    private ?string $requestId;
    /** @var array<int, array{field: string, message: string}> */
    private array $errors;
    private ?int $retryAfter;
    private string $rawBody;

    /**
     * @param array<int, array{field: string, message: string}> $errors
     */
    public function __construct(
        int $status,
        string $title,
        ?string $problemType = null,
        ?string $detail = null,
        ?string $requestId = null,
        array $errors = [],
        ?int $retryAfter = null,
        string $rawBody = '',
        ?Throwable $previous = null,
    ) {
        $this->status = $status;
        $this->title = $title;
        $this->problemType = $problemType;
        $this->detail = $detail;
        $this->requestId = $requestId;
        $this->errors = $errors;
        $this->retryAfter = $retryAfter;
        $this->rawBody = $rawBody;

        $message = $title !== '' ? $title : 'Postia API error';
        if ($detail !== null && $detail !== '') {
            $message .= ': ' . $detail;
        }
        if ($status > 0) {
            $message = sprintf('Postia API error (%d): %s', $status, $message);
        }
        if ($requestId !== null && $requestId !== '') {
            $message .= sprintf(' [request_id=%s]', $requestId);
        }

        parent::__construct($message, $status, $previous);
    }

    /**
     * Parses an HTTP error response (RFC 9457 application/problem+json or fallback) into a PostiaException.
     *
     * @param array<string, string> $headers Lowercased response header map.
     */
    public static function fromResponse(int $status, string $rawBody, array $headers = []): self
    {
        $problemType = null;
        $title = self::defaultReasonPhrase($status);
        $detail = null;
        $requestId = $headers['x-request-id'] ?? null;
        $errors = [];
        $retryAfter = isset($headers['retry-after']) && is_numeric($headers['retry-after'])
            ? (int) $headers['retry-after']
            : null;

        if ($rawBody !== '') {
            $decoded = json_decode($rawBody, true);
            if (is_array($decoded)) {
                if (isset($decoded['type']) && is_string($decoded['type']) && $decoded['type'] !== '') {
                    $problemType = $decoded['type'];
                }
                if (isset($decoded['title']) && is_string($decoded['title']) && $decoded['title'] !== '') {
                    $title = $decoded['title'];
                }
                if (isset($decoded['status']) && is_int($decoded['status'])) {
                    $status = $decoded['status'];
                }
                if (isset($decoded['detail']) && is_string($decoded['detail']) && $decoded['detail'] !== '') {
                    $detail = $decoded['detail'];
                }
                if (isset($decoded['request_id']) && is_string($decoded['request_id']) && $decoded['request_id'] !== '') {
                    $requestId = $decoded['request_id'];
                }
                if (isset($decoded['errors']) && is_array($decoded['errors'])) {
                    foreach ($decoded['errors'] as $item) {
                        if (is_array($item) && isset($item['field'], $item['message'])) {
                            $errors[] = [
                                'field' => (string) $item['field'],
                                'message' => (string) $item['message'],
                            ];
                        }
                    }
                }
            }
        }

        return new self(
            status: $status,
            title: $title,
            problemType: $problemType,
            detail: $detail,
            requestId: $requestId,
            errors: $errors,
            retryAfter: $retryAfter,
            rawBody: $rawBody,
        );
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getProblemType(): ?string
    {
        return $this->problemType;
    }

    /**
     * Returns the trailing error code extracted from the problem type URI
     * (for example, "validation_failed" or "credits_exhausted"), or null.
     */
    public function getErrorCode(): ?string
    {
        if ($this->problemType === null || $this->problemType === '') {
            return null;
        }
        $trimmed = rtrim($this->problemType, '/');
        $pos = strrpos($trimmed, '/');
        if ($pos === false) {
            return $trimmed;
        }
        $segment = substr($trimmed, $pos + 1);
        return $segment !== '' ? $segment : null;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getDetail(): ?string
    {
        return $this->detail;
    }

    public function getRequestId(): ?string
    {
        return $this->requestId;
    }

    /**
     * @return array<int, array{field: string, message: string}>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }

    public function getRawBody(): string
    {
        return $this->rawBody;
    }

    private static function defaultReasonPhrase(int $status): string
    {
        return match ($status) {
            400 => 'Bad Request',
            401 => 'Unauthorized',
            402 => 'Payment Required',
            403 => 'Forbidden',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            409 => 'Conflict',
            413 => 'Content Too Large',
            422 => 'Unprocessable Entity',
            429 => 'Too Many Requests',
            500 => 'Internal Server Error',
            502 => 'Bad Gateway',
            503 => 'Service Unavailable',
            504 => 'Gateway Timeout',
            default => 'HTTP Error',
        };
    }
}
