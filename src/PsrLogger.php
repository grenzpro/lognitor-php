<?php

/**
 * Lognitor PHP SDK — PSR-3 Compatible Logger
 * Copyright (c) 2026 Lognitor Inc. All rights reserved.
 */

declare(strict_types=1);

namespace Lognitor;

/**
 * The messages have no type here, because psr/log 1 has none and psr/log 2 and 3 allow that:
 * it's a string or an object with __toString().
 */
final class PsrLogger implements LoggerInterface
{
    private Client $client;

    public function __construct(?Client $client = null)
    {
        $this->client = $client ?? Lognitor::getInstance();
    }

    public function emergency($message, array $context = []): void
    {
        $this->client->fatal(self::text($message, $context), $this->buildOptions($context));
    }

    public function alert($message, array $context = []): void
    {
        $this->client->fatal(self::text($message, $context), $this->buildOptions($context));
    }

    public function critical($message, array $context = []): void
    {
        $this->client->fatal(self::text($message, $context), $this->buildOptions($context));
    }

    public function error($message, array $context = []): void
    {
        $this->client->error(self::text($message, $context), $this->buildOptions($context));
    }

    public function warning($message, array $context = []): void
    {
        $this->client->warn(self::text($message, $context), $this->buildOptions($context));
    }

    public function notice($message, array $context = []): void
    {
        $this->client->info(self::text($message, $context), $this->buildOptions($context));
    }

    public function info($message, array $context = []): void
    {
        $this->client->info(self::text($message, $context), $this->buildOptions($context));
    }

    public function debug($message, array $context = []): void
    {
        $this->client->debug(self::text($message, $context), $this->buildOptions($context));
    }

    public function log($level, $message, array $context = []): void
    {
        $mapped = match ((string)$level) {
            'emergency', 'alert', 'critical' => 'fatal',
            'error' => 'error',
            'warning' => 'warn',
            'notice', 'info' => 'info',
            'debug' => 'debug',
            default => 'info',
        };
        $this->client->log($mapped, self::text($message, $context), $this->buildOptions($context));
    }

    /**
     * The message with its {placeholders} filled in from the context. One without a value that can
     * be written as text stays as it is; the context is sent as metadata as well.
     *
     * @param string|\Stringable $message
     * @param mixed[] $context
     */
    private static function text($message, array $context): string
    {
        $message = (string)$message;
        if (!str_contains($message, '{')) {
            return $message;
        }
        $values = [];
        foreach ($context as $key => $value) {
            if (!str_contains($message, "{{$key}}")) {
                continue;
            }
            try {
                $values["{{$key}}"] = match (true) {
                    $value === null, is_bool($value) => (string)json_encode($value),
                    is_scalar($value) => (string)$value,
                    $value instanceof \Throwable => $value->getMessage(),
                    $value instanceof \DateTimeInterface => $value->format(\DateTimeInterface::ATOM),
                    $value instanceof \Stringable => (string)$value,
                    default => "{{$key}}",
                };
            } catch (\Throwable $e) {
                // An object that can't be written as text
            }
        }
        return strtr($message, $values);
    }

    /**
     * @param mixed[] $context
     * @return array<string, mixed>
     */
    private function buildOptions(array $context): array
    {
        $options = [];
        if (isset($context['exception']) && $context['exception'] instanceof \Throwable) {
            $options['error'] = $context['exception'];
            unset($context['exception']);
        }
        if (!empty($context)) {
            $options['metadata'] = $context;
        }
        return $options;
    }
}
