<?php

/**
 * Lognitor PHP SDK — Laravel Service Provider
 * Copyright (c) 2026 Lognitor Inc. All rights reserved.
 */

declare(strict_types=1);

namespace Lognitor\Integrations\Laravel;

use Lognitor\Client;
use Lognitor\Lognitor;

/**
 * Extends Illuminate\Support\ServiceProvider which is always available at runtime
 * in Laravel apps. No composer dependency needed — Laravel provides the base class.
 *
 * Laravel owns PHP's error and exception handlers, so the SDK does not install its
 * own here. Exceptions reach Lognitor through Laravel's exception handler instead
 * (the same path as Laravel's own logging, so `dontReport` and friends still apply).
 */
class LognitorServiceProvider extends \Illuminate\Support\ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom($this->getConfigPath(), 'lognitor');

        $this->app->singleton(Client::class, function ($app) {
            /** @var array<string, mixed> $config */
            $config = $app['config']['lognitor'] ?? [];
            $config['capture_global_errors'] = false;
            if (empty($config['api_key'])) {
                // Not configured (local dev, CI): stay quiet and keep nothing in memory.
                $config['enabled'] = false;
            }
            return Lognitor::init($config);
        });

        $this->app->alias(Client::class, 'lognitor');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                $this->getConfigPath() => $this->app->configPath('lognitor.php'),
            ], 'lognitor-config');

            $this->commands([TestCommand::class]);
        }

        try {
            $client = $this->app->make(Client::class);
        } catch (\Throwable $e) {
            return;
        }
        if (!$client->getConfig()->enabled) {
            return;
        }

        $this->reportExceptions();
        $this->flushInQueueWorkers();
    }

    private function reportExceptions(): void
    {
        // make('config') is what $this->app['config'] does; the Application contract
        // doesn't declare ArrayAccess (the concrete class does).
        if (!($this->app->make('config')->get('lognitor.report_exceptions') ?? true)) {
            return;
        }

        $this->callAfterResolving(\Illuminate\Contracts\Debug\ExceptionHandler::class, function ($handler): void {
            if (!is_object($handler) || !method_exists($handler, 'reportable')) {
                return;
            }
            $handler->reportable(function (\Throwable $e): void {
                try {
                    Lognitor::captureException($e);
                    // Long-running processes (queue workers, schedulers) don't end after
                    // each error, so send it now instead of waiting for shutdown.
                    if ($this->app->runningInConsole()) {
                        Lognitor::flush();
                    }
                } catch (\Throwable $ignored) {
                    // Never let reporting break the application.
                }
            });
        });
    }

    private function flushInQueueWorkers(): void
    {
        if (!$this->app->bound('events')) {
            return;
        }
        $this->app->make('events')->listen(
            [
                'Illuminate\Queue\Events\JobProcessed',
                'Illuminate\Queue\Events\JobFailed',
                'Illuminate\Queue\Events\Looping', // also while it waits for jobs: repeats of an error may be due
            ],
            static function (): void {
                try {
                    Lognitor::flush();
                } catch (\Throwable $ignored) {
                    // swallow
                }
            },
        );
    }

    private function getConfigPath(): string
    {
        return __DIR__ . '/../../../config/lognitor.php';
    }
}
