<?php

/**
 * Lognitor PHP SDK — Laravel Middleware
 * Copyright (c) 2026 Lognitor Inc. All rights reserved.
 */

declare(strict_types=1);

namespace Lognitor\Integrations\Laravel;

use Lognitor\Lognitor;
use Lognitor\Utils;

class LognitorMiddleware
{
    /** @var list<string> */
    private array $ignoreRoutes = [];
    private bool $captureUser = false;
    private bool $configLoaded = false;

    private function loadConfig(): void
    {
        if ($this->configLoaded) {
            return;
        }
        $this->configLoaded = true;
        if (function_exists('config')) {
            $this->ignoreRoutes = config('lognitor.ignore_routes', ['/health', '/ready']) ?? [];
            $this->captureUser = (bool)(config('lognitor.capture_user', false));
        }
    }

    public function handle(mixed $request, \Closure $next): mixed
    {
        $this->loadConfig();

        // Laravel's path() is "/" for the home page and "orders/1" elsewhere.
        $path = ltrim(Utils::scrubUrl($request->path()), '/');
        foreach ($this->ignoreRoutes as $ignored) {
            if (str_starts_with($path, ltrim($ignored, '/'))) {
                return $next($request);
            }
        }

        $requestId = Utils::uuid();
        $startTime = microtime(true);
        $method = $request->method();

        if ($this->captureUser && $request->user()) {
            try {
                Lognitor::setUser([
                    'id' => (string)$request->user()->getAuthIdentifier(),
                    'email' => $request->user()->email ?? null,
                    'name' => $request->user()->name ?? null,
                ]);
            } catch (\Throwable $e) {
                // swallow
            }
        }

        Lognitor::addBreadcrumb('http', 'request', "{$method} /{$path}", 'info', [
            'method' => $method, 'path' => $path, 'request_id' => $requestId,
        ]);

        // Exceptions are reported through Laravel's exception handler (see the service
        // provider); catching them here as well would send each one twice.
        $response = $next($request);

        $duration = (microtime(true) - $startTime) * 1000;
        $status = $response->getStatusCode();

        // Send to /ingest/requests
        $config = Lognitor::getInstance()->getConfig();
        $entry = [
            'method' => $method,
            'path' => "/{$path}",
            'status_code' => $status,
            'duration_ms' => (int) round($duration), // the API stores whole milliseconds
            'request_id' => $requestId,
            'route' => $request->route()?->uri() ?? "/{$path}",
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'host' => $request->getHost(),
            'scheme' => $request->getScheme(),
            'runtime' => 'php',
            'runtime_version' => PHP_VERSION,
            'timestamp' => Utils::isoNow(),
            'environment' => $config->environment ?? null,
            'service' => $config->service ?? null,
            'version' => $config->version ?? null,
        ];
        // Sizes in bytes, each only when known: the Content-Length headers, or the content a
        // buffered response holds. A streamed or file response without one is left out.
        $requestSize = Utils::requestSizeBytes($request);
        if ($requestSize !== null) {
            $entry['request_size_bytes'] = $requestSize;
        }
        $responseSize = Utils::responseSizeBytes($response, (string) $method);
        if ($responseSize !== null) {
            $entry['response_size_bytes'] = $responseSize;
        }
        Lognitor::queueRequestLog($entry);

        return $response;
    }
}
