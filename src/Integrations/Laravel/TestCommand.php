<?php

/**
 * Lognitor PHP SDK — Laravel Artisan Test Command
 * Copyright (c) 2026 Lognitor Inc. All rights reserved.
 */

declare(strict_types=1);

namespace Lognitor\Integrations\Laravel;

use Lognitor\Client;
use Lognitor\CurlTransport;
use Lognitor\TransportInterface;
use Lognitor\TransportResponse;

class TestCommand extends \Illuminate\Console\Command
{
    protected $signature = 'lognitor:test';
    protected $description = 'Send a test log to verify Lognitor configuration';

    public function handle(): int
    {
        /** @var array<string, mixed> $config */
        $config = (array) config('lognitor', []);

        if (empty($config['api_key'])) {
            $this->error('LOGNITOR_API_KEY is not set. Add it to your .env file (Lognitor dashboard → Project → API keys).');
            return 1;
        }
        if (array_key_exists('enabled', $config) && !$config['enabled']) {
            $this->error('Lognitor is disabled (LOGNITOR_ENABLED=false).');
            return 1;
        }

        $url = rtrim((string) ($config['api_url'] ?? 'https://api.lognitor.com/api/v1'), '/');
        $this->line("Sending a test log to {$url} ...");

        // A one-off client whose transport remembers the response, so we can report
        // what the server actually said (the normal client never throws).
        $inner = $config['transport'] ?? new CurlTransport();
        $recorder = new class ($inner) implements TransportInterface {
            public ?TransportResponse $last = null;
            public function __construct(private TransportInterface $inner) {}
            public function send(string $url, mixed $payload, array $headers): TransportResponse
            {
                // Once: the command reports the first answer, so don't try again when it ends
                return $this->last ??= $this->inner->send($url, $payload, $headers);
            }
        };

        try {
            $client = new Client(array_merge($config, [
                'transport' => $recorder,
                'capture_global_errors' => false,
                'min_level' => null,
                'max_retries' => 0,
            ]));
            $eventId = $client->info('Test log from artisan lognitor:test', [
                'metadata' => ['source' => 'artisan_command'],
            ]);
            $client->flush();
        } catch (\Throwable $e) {
            $this->error("Failed to send test log: {$e->getMessage()}");
            return 1;
        }

        $status = $recorder->last?->status ?? 0;
        if ($status >= 200 && $status < 300) {
            $this->info("Lognitor accepted the test log (HTTP {$status}, ID: {$eventId}). It appears in your dashboard within seconds.");
            return 0;
        }
        if ($status === 401 || $status === 403) {
            $this->error("Lognitor rejected the API key (HTTP {$status}). Check LOGNITOR_API_KEY.");
            return 1;
        }
        if ($status === 0) {
            $this->error("Could not reach {$url}. Check LOGNITOR_API_URL and your network.");
            return 1;
        }
        $this->error("Lognitor returned HTTP {$status}; the test log was not accepted.");
        return 1;
    }
}
