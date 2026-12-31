<?php

/**
 * Lognitor PHP SDK — Batch Buffer
 * Copyright (c) 2026 Lognitor Inc. All rights reserved.
 */

declare(strict_types=1);

namespace Lognitor;

/** A queue sent in batches: the logs, or with another path and key the request logs. */
final class BatchBuffer
{
    /** The API can't be reached, also after max_retries quick tries: seconds until the next one. */
    private const RETRY_LATER = 30.0;
    /** A batch that fails this often while the API takes others is given up. */
    private const MAX_STRIKES = 10;

    /** @var list<array<string, mixed>> */
    private array $buffer = [];
    private Config $config;
    private TransportInterface $transport;
    private bool $paused = false;
    private bool $authFailed = false;
    /** Until when (monotonic, in seconds) to send nothing, because the API doesn't take logs. */
    private float $heldUntil = 0.0;
    /** Failed tries in a row; zero while only the rate limit holds things up. */
    private int $failures = 0;
    /** Whether the last failed try took long: PHP waits for the answer, so don't ask again soon. */
    private bool $silent = false;
    private bool $tookOthers = false;
    /** @var array<string, mixed>|null The first entry of a batch that failed while others didn't. */
    private ?array $suspect = null;
    private int $strikes = 0;
    private string $path;
    private string $itemsKey;
    private int $batchSize;
    /** @var callable */
    private $debugLog;
    /** @var callable|null */
    private $onSampleRates;
    /** @var callable|null */
    private $onAuthError;
    /** @var callable|null */
    private $onRejected;
    /** @var array<string, true> */
    private array $warnedCodes = [];

    public function __construct(
        Config $config,
        TransportInterface $transport,
        callable $debugLog,
        ?callable $onSampleRates = null,
        ?callable $onAuthError = null,
        ?callable $onRejected = null,
        string $path = '/ingest',
        string $itemsKey = 'logs',
        ?int $batchSize = null,
    ) {
        $this->config = $config;
        $this->transport = $transport;
        $this->debugLog = $debugLog;
        $this->onSampleRates = $onSampleRates;
        $this->onAuthError = $onAuthError;
        $this->onRejected = $onRejected;
        $this->path = $path;
        $this->itemsKey = $itemsKey;
        $this->batchSize = $batchSize ?? $config->batchSize;
    }

    /** @param array<string, mixed> $log */
    public function add(array $log): void
    {
        if ($this->authFailed) {
            return;
        }
        if (count($this->buffer) >= $this->config->maxQueueSize) {
            array_shift($this->buffer);
            ($this->debugLog)('Buffer full, dropped oldest log');
        }
        $this->buffer[] = $log;

        if (count($this->buffer) >= $this->batchSize && !$this->paused) {
            $this->flush();
        }
    }

    public function pause(): void
    {
        $this->paused = true;
    }

    public function resume(): void
    {
        $this->paused = false;
        if (!empty($this->buffer)) {
            $this->flush();
        }
    }

    /**
     * Send everything queued. When the API doesn't take logs right now, wait until it does, but no
     * longer than $maxWait seconds in all; what can't be sent by then stays queued. While the API
     * can't be reached, stop at $giveUpAt. With $last, for the end of the process, try at once even
     * if the last try failed.
     */
    public function sendAll(float $maxWait, float $giveUpAt, bool $last = false): void
    {
        if ($last && $this->unreachable()) {
            $this->startOver();
        }
        while (!empty($this->buffer) && !$this->paused && !$this->authFailed) {
            $wait = $this->held();
            if ($wait > $maxWait || ($this->unreachable() && self::now() + $wait > $giveUpAt)) {
                return;
            }
            usleep((int) ceil($wait * 1_000_000));
            $maxWait -= $wait;
            $this->flush();
        }
    }

    /** How many entries wait because the API doesn't take them right now. */
    public function waiting(): int
    {
        return $this->held() > 0 ? count($this->buffer) : 0;
    }

    /** Whether they wait because the API can't be reached, and not for the rate limit. */
    public function unreachable(): bool
    {
        return $this->failures > 0;
    }

    /** Whether the API didn't even answer the last time. */
    public function unanswered(): bool
    {
        return $this->unreachable() && $this->silent;
    }

    /**
     * The API didn't take this batch, which came from position $start, for now: keep it, and send
     * nothing for a while. $took is how many seconds the try took.
     *
     * @param list<array<string, mixed>> $batch
     */
    public function putBack(array $batch, NotTakenException $error, int $start = 0, float $took = 0.0): void
    {
        if (empty($batch)) {
            return;
        }
        $wait = $error->wait;
        if ($wait !== null) {
            $this->failures = 0;
        } else {
            if ($this->tookOthers) {
                $this->tookOthers = false;
                $this->strikes = $batch[0] === $this->suspect ? $this->strikes + 1 : 1;
                $this->suspect = $batch[0];
                if ($this->strikes >= self::MAX_STRIKES) {
                    $this->suspect = null;
                    ($this->debugLog)("{$error->getMessage()}: gave up on " . count($batch) . " {$this->itemsKey}, as the API takes others");
                    return;
                }
            }
            $this->silent = $took >= 1.0;
            $quick = $this->failures < $this->config->maxRetries && !$this->silent;
            $wait = $quick ? Utils::jitteredBackoff($this->failures) : self::RETRY_LATER;
            $this->failures++;
        }
        $this->heldUntil = self::now() + $wait;
        array_splice($this->buffer, $start, 0, $batch);
        $lost = max(0, count($this->buffer) - $this->config->maxQueueSize);
        array_splice($this->buffer, 0, $lost); // Full: the oldest go, as in add()
        ($this->debugLog)(
            "{$error->getMessage()}: sending again in " . round($wait) . 's, ' . count($this->buffer) . " {$this->itemsKey} queued"
            . ($lost > 0 ? ", dropped the {$lost} oldest (queue full)" : '')
        );
    }

    /** Try again at once. */
    public function startOver(): void
    {
        $this->failures = 0;
        $this->heldUntil = 0.0;
    }

    private function held(): float
    {
        return max(0.0, $this->heldUntil - self::now());
    }

    public static function now(): float
    {
        return hrtime(true) / 1e9;
    }

    /** Send the next batch, unless the API doesn't take logs right now. */
    public function flush(): void
    {
        if ($this->paused || $this->authFailed || empty($this->buffer) || $this->held() > 0) {
            return;
        }

        // The oldest go first, but when the API can't be reached for longer, the batches are tried in
        // turn: it may be due to one of them
        $turn = max(0, $this->failures - $this->config->maxRetries);
        $start = $turn % (int) ceil(count($this->buffer) / $this->batchSize) * $this->batchSize;
        $batch = array_splice($this->buffer, $start, $this->batchSize);
        $payload = [$this->itemsKey => $batch];
        if ($this->itemsKey === 'logs') {
            $payload['batch_id'] = Utils::uuid();
        }
        $headers = ['X-API-Key' => $this->config->apiKey];
        $url = $this->config->apiUrl . $this->path;

        ($this->debugLog)('Flushing ' . count($batch) . " {$this->itemsKey}");

        $began = self::now();
        try {
            $response = $this->request($url, $payload, $headers);
            $this->failures = 0;
            $this->tookOthers = true;
            $this->reportRejected($response);
            $sr = $response->headers['x-lognitor-sample-rates'] ?? null;
            if ($sr && $this->onSampleRates) {
                try {
                    ($this->onSampleRates)(json_decode($sr, true));
                } catch (\Throwable $e) {
                    // ignore
                }
            }
        } catch (NotTakenException $e) {
            $this->putBack($batch, $e, $start, self::now() - $began);
        } catch (\Throwable $e) {
            ($this->debugLog)('Batch of ' . count($batch) . " {$this->itemsKey} dropped ({$e->getMessage()})");
        }
    }

    /**
     * The API takes a batch with 2xx even when it turns some entries away, listing them in "rejected"
     * and "errors": say so (debug log every time, warning once per code in this process) instead of
     * treating the batch as delivered.
     */
    private function reportRejected(TransportResponse $response): void
    {
        $rejected = is_array($response->body) ? ($response->body['rejected'] ?? null) : null;
        if (!is_int($rejected) || $rejected <= 0) {
            return;
        }
        $first = $response->body['errors'][0] ?? null;
        $code = is_string($first['code'] ?? null) ? $first['code'] : 'REJECTED';
        $reason = is_string($first['message'] ?? null) ? "{$code}: {$first['message']}" : $code;
        $what = $rejected . ($this->itemsKey === 'logs' ? ' log' : ' request log') . ($rejected === 1 ? '' : 's');
        ($this->debugLog)("The API rejected {$what} ({$reason})");
        if (!isset($this->warnedCodes[$code])) {
            $this->warnedCodes[$code] = true;
            if ($this->onRejected) {
                ($this->onRejected)("Lognitor: the API rejected {$what} ({$reason}). Further {$code} rejections are only shown with 'debug' => true.");
            }
        }
    }

    /** @param array<string, string> $headers */
    public function sendDirect(string $url, mixed $payload, array $headers): TransportResponse
    {
        return $this->request($url, $payload, $headers);
    }

    public function length(): int
    {
        return count($this->buffer);
    }

    public function updateApiKey(string $key): void
    {
        $this->config->apiKey = $key;
        $this->authFailed = false;
        $this->startOver(); // The limit is per API key
    }

    /**
     * One try. Throws a NotTakenException if the API didn't take it and it can be sent again.
     *
     * @param array<string, string> $headers
     */
    private function request(string $url, mixed $payload, array $headers): TransportResponse
    {
        try {
            $response = $this->transport->send($url, $payload, $headers);
        } catch (\Throwable $e) {
            throw new NotTakenException("The API can't be reached ({$e->getMessage()})");
        }
        $status = $response->status;
        if ($status === 401) {
            $this->authFailed = true;
            if ($this->onAuthError) {
                ($this->onAuthError)();
            }
            throw new \RuntimeException('Invalid API key');
        }
        if ($status === 429) {
            $detail = is_array($response->body) ? ($response->body['detail'] ?? null) : null;
            $detail = is_array($detail) ? $detail : [];
            $code = $detail['code'] ?? null;
            if (!is_string($code) || $code === 'RATE_LIMIT') {
                throw NotTakenException::rateLimited($response->headers['retry-after'] ?? null, $detail['reset_in'] ?? null);
            }
            // A daily or monthly limit: trying again won't help
            $reason = is_string($detail['error'] ?? null) ? "{$code}: {$detail['error']}" : $code;
            ($this->debugLog)("Limit reached, dropping batch ({$reason})");
        } elseif ($status === 0 || $status >= 500) {
            throw new NotTakenException($status === 0 ? "The API can't be reached" : "Server error {$status}");
        } elseif ($status >= 400) {
            ($this->debugLog)("Client error {$status}, dropping");
        }
        return $response;
    }
}
