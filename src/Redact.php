<?php

/**
 * Lognitor PHP SDK — Redaction
 * Copyright (c) 2026 Lognitor Inc. All rights reserved.
 */

declare(strict_types=1);

namespace Lognitor;

final class Redact
{
    /** @var array<string, string> */
    private const BUILTIN_PATTERNS = [
        'creditCard' => '/\b(?:\d[ -]*?){13,19}\b/',
        'email' => '/\b[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Z|a-z]{2,}\b/',
        'bearer' => '/Bearer\s+[A-Za-z0-9\-._~+\/]+=*/',
        'ssn' => '/\b\d{3}-\d{2}-\d{4}\b/',
    ];

    /**
     * Fields the package fills in itself: without the time, the API can't take the log. And the user's email,
     * which is sent on purpose.
     */
    private const OWN_FIELDS = '/^(?:level|timestamp|breadcrumbs\[\d+\]\.(?:level|timestamp)|_sdk\..+|user\.email)$/D';

    /**
     * They connect a log with its session, request, release and error. Digits in one can look like a card number,
     * so one of the form that packages make stays as it is. Any other can be a personal detail.
     */
    private const ID_FIELDS = ['session_id', 'request_id', 'release_id', 'fingerprint'];
    private const GENERATED_ID = '/^(?:[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}|[0-9a-f]{64})$/D';

    /**
     * Redact every text in $obj, except OWN_FIELDS and generated IDs.
     *
     * @param list<string> $patterns
     */
    public static function redactPayload(mixed $obj, array $patterns, string $path = ''): mixed
    {
        if (empty($patterns)) {
            return $obj;
        }
        $regexes = self::getRegexes($patterns);
        return self::deep($obj, $regexes, $path);
    }

    /**
     * @param array<mixed> $patterns Built-in names or regexes, from config (unchecked)
     * @return list<string>
     */
    private static function getRegexes(array $patterns): array
    {
        $result = [];
        foreach ($patterns as $p) {
            if (isset(self::BUILTIN_PATTERNS[$p])) {
                $result[] = self::BUILTIN_PATTERNS[$p];
            } elseif (is_string($p) && @preg_match($p, '') !== false) {
                $result[] = $p;
            }
        }
        return $result;
    }

    /**
     * @param list<string> $regexes
     * @param list<string> $parents IDs of the references that lead here
     */
    private static function deep(mixed $obj, array $regexes, string $path, array $parents = []): mixed
    {
        if (is_string($obj)) {
            if (preg_match(self::OWN_FIELDS, $path) || (in_array($path, self::ID_FIELDS, true) && preg_match(self::GENERATED_ID, $obj))) {
                return $obj;
            }
            foreach ($regexes as $rx) {
                $obj = preg_replace($rx, '[REDACTED]', $obj) ?? $obj;
            }
            return $obj;
        }
        if (is_object($obj)) {
            $sent = json_decode(Utils::safeJsonEncode($obj), true);
            $redacted = self::deep($sent, $regexes, $path);
            return $redacted === $sent ? $obj : $redacted;
        }
        if (is_array($obj)) {
            $result = [];
            $isList = $obj === [] || array_keys($obj) === range(0, count($obj) - 1);
            foreach ($obj as $k => $v) {
                $childPath = $isList ? "{$path}[{$k}]" : ($path ? "{$path}.{$k}" : (string)$k);
                $reference = \ReflectionReference::fromArrayElement($obj, $k)?->getId();
                if ($reference !== null && in_array($reference, $parents, true)) {
                    $result[$k] = '[Circular]';
                    continue;
                }
                $result[$k] = self::deep($v, $regexes, $childPath, $reference === null ? $parents : [...$parents, $reference]);
            }
            return $result;
        }
        return $obj;
    }
}
