# lognitor/lognitor

Official Lognitor SDK for PHP — log management, error tracking, and monitoring.

## Install

```bash
composer require lognitor/lognitor
```

## Quick Start

```php
use Lognitor\Lognitor;

Lognitor::init([
    'api_key' => 'your-api-key',
    'service' => 'my-php-app',
    'environment' => 'production',
]);

Lognitor::info('Server started');
```

## Log Levels

```php
Lognitor::debug('Cache miss', ['metadata' => ['key' => 'user:123']]);
Lognitor::info('Order created', ['metadata' => ['order_id' => 'ord_456']]);
Lognitor::warn('Rate limit approaching');
Lognitor::error('Payment failed', ['error' => new \RuntimeException('Card declined')]);
Lognitor::fatal('Database corrupted');
```

## Error Tracking

```php
try {
    processPayment($order);
} catch (\Throwable $e) {
    Lognitor::captureException($e, ['metadata' => ['order_id' => $order->id]]);
}
```

PHP errors, uncaught exceptions and fatal errors are captured automatically. The SDK passes each one on to
the handler that was installed before it (or to PHP's default), so your application behaves exactly as
without the SDK. Errors silenced with `@` or excluded by `error_reporting` are not sent. Turn this off with
`'capture_global_errors' => false`.

## User Context

```php
Lognitor::setUser(['id' => 'user_123', 'email' => 'alice@example.com']);
Lognitor::clearUser();
```

## Laravel

Works with Laravel 10, 11, 12 and 13. The service provider is discovered automatically.

1. Install the package and add your project's API key to `.env`:

   ```bash
   composer require lognitor/lognitor
   ```

   ```env
   LOGNITOR_API_KEY=your-api-key
   LOGNITOR_SERVICE=my-laravel-app   # optional, defaults to APP_NAME
   LOGNITOR_ENVIRONMENT=production   # optional, defaults to APP_ENV
   ```

2. Check the connection:

   ```bash
   php artisan lognitor:test
   ```

That's all for errors: every exception Laravel reports (the ones it writes to `storage/logs`) is sent to Lognitor,
from web requests, queue jobs and Artisan commands. Exceptions in Laravel's `dontReport` list are skipped, and
Laravel's own error pages and logging don't change. Send your own logs with `Lognitor::info(...)` and friends
(Laravel's `Log::` facade is not forwarded).

### Request logs (paid plans)

To record every HTTP request (method, path, status, duration, request and response size), add the middleware.

Laravel 11 and later, in `bootstrap/app.php`:

```php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->append(\Lognitor\Integrations\Laravel\LognitorMiddleware::class);
})
```

Laravel 10, in `app/Http/Kernel.php`:

```php
protected $middleware = [
    // ...
    \Lognitor\Integrations\Laravel\LognitorMiddleware::class,
];
```

### Options

Publish the config file to change the defaults:

```bash
php artisan vendor:publish --tag=lognitor-config
```

| Option | Default | Description |
|---|---|---|
| `report_exceptions` | `true` | Send exceptions Laravel reports (`LOGNITOR_REPORT_EXCEPTIONS`) |
| `ignore_routes` | `['/health', '/ready']` | Paths the middleware skips |
| `capture_user` | `false` | Attach the signed-in user's id, email and name to logs |
| `enabled` | `true` | Turn the SDK off (`LOGNITOR_ENABLED=false`) |

Without `LOGNITOR_API_KEY` (local development, CI) the SDK stays off and sends nothing.

## Configuration

| Option | Default | Description |
|---|---|---|
| `api_key` | *required* | Project API key |
| `service` | `null` | Service name |
| `environment` | `null` | Environment |
| `batch_size` | `25` | Logs per batch |
| `flush_interval` | `5.0` | Not used by the PHP SDK: logs are sent every `batch_size` logs and when the process ends |
| `max_retries` | `3` | Quick retries after a network or server error; then one every 30 seconds |
| `min_level` | `null` | Minimum level to send |
| `redact_patterns` | `[]` | PII patterns to redact |
| `before_send` | `null` | Transform/filter callback |
| `capture_global_errors` | `true` | Install PHP error and exception handlers (the Laravel integration turns this off; Laravel reports exceptions instead) |

Over your plan's rate limit (requests a minute), logs stay queued and go out when the API takes them
again. A script or queue worker waits up to 2 minutes for that when it ends. A web request waits at most
7 seconds after its last line, so a very busy site can lose logs over the limit: a larger `batch_size`
doesn't help there, since each page sends its own batch, but a higher `min_level` or plan does.

While the API can't be reached, a script or queue worker keeps its logs queued (at most `max_queue_size`,
1,000 by default) and sends them with a later batch or `flush()` once the API is back; when it ends, it
tries for about 10 seconds. A web request tries for about 2 seconds after its last line, or 5 when the API
doesn't answer; its logs are then lost.

## More

- Child loggers: `$client->child(['service' => 'payments'])`
- Timers: `$t = Lognitor::startTimer(); $t->end('Done');`
- Heartbeat: `Lognitor::heartbeat('token')->wrap(fn() => job())`
- Releases: `Lognitor::registerRelease(['version' => '2.0'])`
- PSR-3 logger: `new \Lognitor\PsrLogger()`, a `Psr\Log\LoggerInterface` when `psr/log` is installed
- Symfony: `LognitorBundle` available
- WordPress: Plugin included

Full documentation: [docs.lognitor.com](https://docs.lognitor.com)

## Compatibility

PHP 8.0+. Requires `ext-curl` and `ext-json`.
