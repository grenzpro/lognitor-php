<?php

/**
 * Lognitor PHP SDK — Utilities
 * Copyright (c) 2026 Lognitor Inc. All rights reserved.
 */

declare(strict_types=1);

namespace Lognitor;

final class Utils
{
    public static function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    public static function isoNow(): string
    {
        return gmdate('Y-m-d\TH:i:s.') . sprintf('%03d', (int)(microtime(true) * 1000) % 1000) . 'Z';
    }

    public static function sha256(string $input): string
    {
        return hash('sha256', $input);
    }

    public static function normalizeMessage(string $message): string
    {
        $result = preg_replace('/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i', '<UUID>', $message) ?? $message;
        $result = preg_replace('/\b0x[0-9a-fA-F]+\b/', '<HEX>', $result) ?? $result;
        $result = preg_replace('/\bhttps?:\/\/\S+/', '<URL>', $result) ?? $result;
        $result = preg_replace('/\b\d+\b/', '<N>', $result) ?? $result;
        return $result;
    }

    public static function getTopStackFrame(string $stack): string
    {
        $lines = explode("\n", $stack);
        foreach (array_slice($lines, 1) as $line) {
            $trimmed = trim($line);
            if (str_starts_with($trimmed, '#') || str_starts_with($trimmed, 'at ')) {
                return $trimmed;
            }
        }
        return '';
    }

    private const SCRUB_PARAMS = [
        'token', 'password', 'secret', 'key', 'authorization', 'session',
        'credit_card', 'api_key', 'apiKey', 'access_token', 'refresh_token',
    ];

    /** @param list<string> $extraParams */
    public static function scrubUrl(string $url, array $extraParams = []): string
    {
        $params = array_merge(self::SCRUB_PARAMS, $extraParams);
        $parsed = parse_url($url);
        if (!isset($parsed['query'])) {
            return $url;
        }
        parse_str($parsed['query'], $qs);
        $changed = false;
        foreach ($qs as $key => $value) {
            // parse_str() gives numeric names ("?1702739200", "?0=a") as int keys.
            $name = (string) $key;
            if (in_array($name, $params, true) || in_array(strtolower($name), $params, true)) {
                $qs[$key] = '[FILTERED]';
                $changed = true;
            }
        }
        if (!$changed) {
            return $url;
        }
        $parsed['query'] = http_build_query($qs);
        return self::unparseUrl($parsed);
    }

    /** @param array<string, mixed> $parsed */
    private static function unparseUrl(array $parsed): string
    {
        $scheme = isset($parsed['scheme']) ? $parsed['scheme'] . '://' : '';
        $host = $parsed['host'] ?? '';
        $port = isset($parsed['port']) ? ':' . $parsed['port'] : '';
        $path = $parsed['path'] ?? '';
        $query = isset($parsed['query']) ? '?' . $parsed['query'] : '';
        $fragment = isset($parsed['fragment']) ? '#' . $parsed['fragment'] : '';
        return $scheme . $host . $port . $path . $query . $fragment;
    }

    public static function jitteredBackoff(int $attempt): float
    {
        $base = pow(2, $attempt) * 1.0;
        $jitter = $base * 0.25 * (mt_rand() / mt_getrandmax() * 2 - 1);
        return max(0.1, $base + $jitter);
    }

    public static function safeJsonEncode(mixed $data): string
    {
        $result = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return $result !== false ? $result : '{}';
    }

    public static function safeJsonSize(mixed $data): int
    {
        return strlen(self::safeJsonEncode($data));
    }

    /** @param list<string> $skipPatterns */
    public static function getCallerInfo(array $skipPatterns = []): ?string
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 5);
        foreach (array_slice($trace, 2) as $frame) {
            $file = $frame['file'] ?? '';
            $skip = false;
            foreach ($skipPatterns as $pattern) {
                if (str_contains($file, $pattern)) {
                    $skip = true;
                    break;
                }
            }
            if ($skip) {
                continue;
            }
            if ($file) {
                return $file . ':' . ($frame['line'] ?? 0);
            }
        }
        return null;
    }

    /** The largest size the API can store: its size columns are 32-bit integers. */
    public const MAX_SIZE_BYTES = 2147483647;

    /**
     * A body size in bytes from a Content-Length header value, or null when the header is
     * missing, isn't one whole number, or is too large for the API to store. Never a guess:
     * null leaves the field out of the request log.
     */
    public static function contentLengthBytes(mixed $value): ?int
    {
        if (is_string($value) && preg_match('/\A\s*([0-9]+)\s*\z/', $value, $m) === 1) {
            $value = (int) $m[1];   // a number past PHP_INT_MAX becomes PHP_INT_MAX: too large below
        }
        if (!is_int($value) || $value < 0 || $value > self::MAX_SIZE_BYTES) {
            return null;
        }
        return $value;
    }

    /**
     * Responses to HEAD requests and 1xx, 204 and 304 responses send no body, whatever their
     * Content-Length says (for HEAD it is the size of the GET response).
     */
    public static function responseHasBody(string $method, int $status): bool
    {
        return strtoupper($method) !== 'HEAD' && !($status >= 100 && $status < 200) && $status !== 204 && $status !== 304;
    }

    /**
     * The request body's size from its Content-Length header, for a Symfony HttpFoundation request
     * (Laravel's included); null when there is none. The body itself is never read.
     */
    public static function requestSizeBytes(mixed $request): ?int
    {
        try {
            $headers = is_object($request) && isset($request->headers) ? $request->headers : null;
            if (!is_object($headers) || !method_exists($headers, 'get')) {
                return null;
            }
            return self::contentLengthBytes($headers->get('Content-Length'));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The response body's size, for a Symfony HttpFoundation response (Laravel's included): its
     * Content-Length header, or else the length in bytes of the content it already holds as a
     * string (Laravel and Symfony leave Content-Length to the web server). Streamed and file
     * responses hold no content (getContent() is false): without a Content-Length their size is
     * left out (null).
     */
    public static function responseSizeBytes(mixed $response, string $method): ?int
    {
        try {
            if (!is_object($response) || !method_exists($response, 'getStatusCode')) {
                return null;
            }
            if (!self::responseHasBody($method, (int) $response->getStatusCode())) {
                return null;
            }
            $headers = isset($response->headers) ? $response->headers : null;
            if (is_object($headers) && method_exists($headers, 'get')) {
                $size = self::contentLengthBytes($headers->get('Content-Length'));
                if ($size !== null) {
                    return $size;
                }
            }
            if (method_exists($response, 'getContent')) {
                $content = $response->getContent();
                if (is_string($content)) {
                    return self::contentLengthBytes(strlen($content));
                }
            }
            return null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
