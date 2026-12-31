# lognitor/lognitor (PHP) — Developer Guide

## Installation

```bash
composer require lognitor/lognitor
```

---

## Quick Start

```php
use Lognitor\Lognitor;

Lognitor::init([
    'api_key' => 'your-api-key',
    'service' => 'my-php-app',
    'environment' => 'production',
    'version' => '1.2.0',
]);

Lognitor::info('Server started');
Lognitor::error('Database connection failed', [
    'error' => ['type' => 'ConnectionError', 'message' => 'ECONNREFUSED'],
    'metadata' => ['host' => 'db.internal', 'port' => 5432],
]);
```

---

## Configuration

```php
use Lognitor\Lognitor;

$client = Lognitor::init([
    // Required
    'api_key' => 'your-api-key',

    // Identity
    'service' => 'payment-service',
    'environment' => 'production',
    'version' => '2.1.0',

    // Batching
    'batch_size' => 25,
    'max_queue_size' => 1000,

    // Retry
    'max_retries' => 3,

    // Filtering
    'min_level' => 'info',
    'enabled' => true,

    // Privacy
    'redact_patterns' => ['email', 'creditCard', 'ssn', 'bearer'],
    'scrub_url_params' => ['token', 'password', 'secret', 'authorization'],

    // Advanced
    'auto_truncate' => true,
    'max_breadcrumbs' => 100,
    'debug' => false,
    'before_send' => function (array $log): ?array {
        if (str_contains($log['message'], 'healthcheck')) return null;
        return $log;
    },
]);
```

### Configuration Options Reference

| Option             | Type             | Default                           | Description                                       |
| ------------------ | ---------------- | --------------------------------- | ------------------------------------------------- |
| `api_key`          | `string`         | —                                 | **Required.** Your project API key.               |
| `api_url`          | `string`         | `https://api.lognitor.com/api/v1` | API endpoint.                                     |
| `service`          | `string`         | `null`                            | Service/app name.                                 |
| `environment`      | `string`         | `null`                            | Environment label.                                |
| `version`          | `string`         | `null`                            | App version.                                      |
| `batch_size`       | `int`            | `25`                              | Logs per batch.                                   |
| `flush_interval`   | `float`          | `5.0`                             | Not used by the PHP SDK: logs are sent every `batch_size` logs and when the process ends. |
| `max_retries`      | `int`            | `3`                               | Quick retries after a network or server error; then one every 30 seconds.                  |
| `max_queue_size`   | `int`            | `1000`                            | Maximum logs held in memory.                      |
| `min_level`        | `string \| null` | `null`                            | Minimum log level.                                |
| `enabled`          | `bool`           | `true`                            | Master switch.                                    |
| `auto_truncate`    | `bool`           | `false`                           | Truncate instead of dropping oversized logs.      |
| `max_breadcrumbs`  | `int`            | `100`                             | Max breadcrumbs. `0` or less keeps none.          |
| `debug`            | `bool`           | `false`                           | Print SDK debug messages.                         |
| `redact_patterns`  | `string[]`       | `[]`                              | Built-in: `email`, `creditCard`, `ssn`, `bearer`. |
| `scrub_url_params` | `string[]`       | `[...]`                           | Query params to scrub from URLs.                  |
| `before_send`      | `callable`       | `null`                            | `fn(array): ?array`. Return `null` to drop.       |

> Check your plan's limits and ingestion quotas at [dashboard.lognitor.com](https://dashboard.lognitor.com).

---

## Log Levels

```php
use Lognitor\Lognitor;

Lognitor::debug('Cache miss', ['metadata' => ['key' => 'user:123']]);
Lognitor::info('Order created', ['metadata' => ['order_id' => 'ord_456']]);
Lognitor::warn('Rate limit approaching', ['metadata' => ['usage' => 850]]);
Lognitor::error('Payment failed', ['error' => new \RuntimeException('Card declined')]);
Lognitor::fatal('Database corrupted');

// Or use log() with explicit level
Lognitor::log('info', 'Custom level call');
```

---

## Per-Log Options

```php
Lognitor::info('User signed up', [
    'metadata' => ['plan' => 'pro', 'referrer' => 'google'],
    'tags' => ['signup', 'marketing'],
    'user' => ['id' => 'user_123', 'email' => 'alice@example.com'],
    'request' => [
        'method' => 'POST', 'url' => '/api/users',
        'status_code' => 201, 'duration_ms' => 45,
    ],
    'perf' => ['duration_ms' => 120, 'memory_mb' => 256],
    'trace' => ['trace_id' => 'abc123', 'span_id' => 'def456'],
    'deploy' => ['commit' => 'a1b2c3d', 'branch' => 'main'],
    'action' => 'user.signup',
    'request_id' => 'req_abc123',
    'session_id' => 'sess_xyz',
    'notify' => true,
    'notify_channels' => ['slack', 'email'],
]);
```

---

## User Context

```php
// Set user — attached to all subsequent logs
Lognitor::setUser([
    'id' => 'user_123',
    'email' => 'alice@example.com',
    'name' => 'Alice',
]);

Lognitor::info('Profile updated'); // Includes user_id

// Override for a single log
Lognitor::info('Admin action', ['user' => ['id' => 'admin_1']]);

// Clear user
Lognitor::clearUser();
```

---

## Global Context, Tags, and Session

```php
// Context merges on each call
Lognitor::setContext(['region' => 'us-east-1']);
Lognitor::setContext(['deploy_id' => 'deploy_456']);

// Tags replace on each call
Lognitor::setTags(['production', 'critical-path']);

// Session ID
Lognitor::setSession('sess_abc123');
```

---

## Error Capturing

```php
// Capture a Throwable
try {
    processPayment($order);
} catch (\Throwable $e) {
    Lognitor::captureException($e, [
        'metadata' => ['order_id' => $order->id],
        'tags' => ['payment', 'critical'],
        'request_id' => 'req_123',
    ]);
}

// PHP errors (E_WARNING, E_NOTICE, etc.) are captured automatically via
// set_error_handler when the SDK is initialized, then passed on to the
// previous handler (or PHP's default). Laravel: see the Laravel section.

// Fatal errors are captured via register_shutdown_function.
```

### Repeated errors

An error that happens again within 5 seconds isn't sent each time. The first one is sent as usual, and its
repeats as one log: the last of them, with their number in `metadata.dedupCount`. Lognitor counts every
one: 100 equal errors in that time are 100 on the Errors page, and 2 logs in your plan's usage.
In a script or web request the repeats are sent when it ends, or with the first log or `flush()` after the
5 seconds. In a Laravel queue worker they are also sent between jobs.

---

## Breadcrumbs

```php
Lognitor::addBreadcrumb('http', 'api', 'GET /api/users 200', 'info', [
    'duration_ms' => 45,
]);

Lognitor::addBreadcrumb('db', 'query', 'SELECT * FROM orders', 'info', [
    'rows' => 1, 'duration_ms' => 12,
]);

// Attached to error/fatal logs automatically
Lognitor::error('Order processing failed', [
    'error' => new \RuntimeException('Insufficient stock'),
]);
```

---

## Timers

```php
$timer = Lognitor::startTimer();
$result = heavyComputation();
$timer->end('Computation finished', [
    'metadata' => ['input_size' => 1000],
    'perf' => ['db_queries' => 5],
]);
// Includes perf.duration_ms automatically
```

---

## Child Loggers

```php
$client = Lognitor::init(['api_key' => 'your-key', 'service' => 'main-app']);

$paymentLogger = $client->child([
    'service' => 'payment-module',
    'metadata' => ['module' => 'payment'],
    'tags' => ['payments'],
]);

$paymentLogger->info('Processing payment');

// Grandchild
$stripeLogger = $paymentLogger->child(['service' => 'stripe-adapter']);
$stripeLogger->info('Charge created');
```

---

## Heartbeat Monitoring

Create a monitor in the [dashboard](https://dashboard.lognitor.com) and use the token.

```php
$hb = Lognitor::heartbeat('your-monitor-token');

// Simple ping
$hb->ping();

// Wrap a callable
$result = $hb->wrap(function () {
    return syncInventory();
});
```

---

## User Feedback

```php
$logId = Lognitor::error('Checkout failed', [
    'error' => new \RuntimeException('Payment timeout'),
]);

Lognitor::submitFeedback([
    'event_id' => $logId,
    'comments' => 'Page froze when I clicked pay',
    'name' => 'Alice',
    'email' => 'alice@acme.com',
]);
```

It returns `true` when the feedback was sent, and `false` when it was not; the PHP error log says why.

---

## Release Tracking

```php
$release = Lognitor::registerRelease([
    'version' => '2.1.0',
    'commit_hash' => 'a1b2c3d4e5f6',
    'branch' => 'main',
    'deployed_by' => 'github-actions',
]);

echo $release['release_id'];
// All subsequent logs include release_id and deploy context
```

---

## Laravel Integration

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

---

## Symfony Integration

```php
// config/packages/lognitor.php
use Lognitor\Integrations\Symfony\LognitorBundle;

return static function ($container) {
    $container->loadFromExtension('lognitor', [
        'api_key' => '%env(LOGNITOR_API_KEY)%',
        'service' => 'my-symfony-app',
        'environment' => '%kernel.environment%',
    ]);
};
```

Register the bundle:

```php
// config/bundles.php
return [
    Lognitor\Integrations\Symfony\LognitorBundle::class => ['all' => true],
];
```

---

## WordPress Integration

```php
// wp-content/plugins/lognitor/lognitor.php is the plugin file.
// Activate it from the WordPress admin panel.
// Configure in wp-config.php:
define('LOGNITOR_API_KEY', 'your-api-key');
define('LOGNITOR_SERVICE', 'my-wordpress-site');
define('LOGNITOR_ENVIRONMENT', 'production');
```

---

## PSR-3 Logger

Use Lognitor as a PSR-3 logger. With `psr/log` installed, as in Laravel and Symfony, it is a
`Psr\Log\LoggerInterface`, so you can pass it to any library that asks for one:

```php
use Lognitor\PsrLogger;

$logger = new PsrLogger(Lognitor::getInstance());

$logger->info('Order created', ['order_id' => 'ord_123']);
$logger->error('Payment failed', [
    'exception' => new \RuntimeException('Card declined'),
]);
$logger->warning('Cache miss for {key}', ['key' => 'user:456']); // Cache miss for user:456
```

Placeholders in the message are filled in from the context, which is sent as metadata as well. An unknown
level is sent as `info`.

---

## Flush and Shutdown

```php
Lognitor::flush();    // Send all buffered logs
Lognitor::shutdown(); // Flush and clean up

// The SDK registers a shutdown function that auto-flushes on script end.
```

Over the plan's rate limit (requests a minute per API key) the logs stay queued, at most `max_queue_size`
of them. `flush()` doesn't wait: call it again later, or let the end of the process send them. There a
script or queue worker waits up to 2 minutes for the limit, a web request at most 7 seconds; what can't be
sent by then is lost, because nothing lives on between PHP requests. A daily or monthly limit is not tried
again (`debug` shows it).

While the API can't be reached (no connection, no answer or a server error) the logs of a script or queue
worker stay queued as well: up to `max_retries` quick tries, then one every 30 seconds, each with the next
full batch or `flush()`. When it ends it tries for about 10 seconds, and prints how many logs were not sent.
A web request tries for about 2 seconds, or 5 when the API doesn't answer; what can't be sent by then is lost.

---

## Pause and Resume

```php
Lognitor::pause();   // Stop sending (still buffers)
Lognitor::resume();  // Resume sending
```

---

## Reconfigure

```php
Lognitor::reconfigure([
    'min_level' => 'warn',
    'enabled' => false,
    'debug' => true,
]);
```
