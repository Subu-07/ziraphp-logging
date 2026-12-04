# ziraphp/logging

[Monolog](https://github.com/Seldaek/monolog) logging for
[ZiraPHP](https://github.com/Subu-07/ZiraPHP): named channels built from
configuration, a PSR-3 logger for your services, and one-line-per-request
logging.

- Drivers for files, daily rotating files, stderr, syslog, PHP's error log,
  stacks of channels, and any Monolog handler.
- Line or JSON formatting; `{placeholders}` in messages are filled from the
  context.
- `PSR-3 LoggerInterface` is bound in the container, so any library that
  takes a logger gets yours.
- `RequestLoggingMiddleware` logs `GET /posts 200 (12.4 ms)`, raising 4xx to
  warnings and 5xx to errors.

```shell
composer require ziraphp/logging
```

Requires PHP 8.2+ and `ziraphp/framework` ^0.1. Add `ziraphp/service-provider`
to configure it from `config/logging.php`.

## Setup

With `ziraphp/service-provider`, `LoggingServiceProvider` is discovered
automatically and reads `config/logging.php`. Without configuration, it logs
everything to `var/log/app.log`.

```php
// config/logging.php
return [
    'default' => 'app',
    'channels' => [
        'app' => ['driver' => 'stack', 'channels' => ['file', 'errors']],
        'file' => ['driver' => 'daily', 'path' => 'var/log/app.log', 'days' => 14, 'level' => 'info'],
        'errors' => ['driver' => 'stderr', 'level' => 'error'],
        'audit' => ['driver' => 'stream', 'path' => 'var/log/audit.log', 'formatter' => 'json'],
        'slack' => ['driver' => 'custom', 'handler' => App\Logging\SlackHandler::class],
    ],
    'processors' => ['uid'],   // added to every channel
    'requests' => 'info',      // log every request at this level; false (default) turns it off
];
```

Relative paths are resolved against the application's base path.

Without `ziraphp/service-provider`, pass the configuration to the provider:

```php
$app->register(new LoggingServiceProvider(['requests' => 'info']));
```

The provider binds `LogManager`, PSR-3's `LoggerInterface` (the default
channel), `LoggerFactory` and `RequestLoggingMiddleware`.

## Logging

Inject `Psr\Log\LoggerInterface`:

```php
use Psr\Log\LoggerInterface;

final class SignInHandler
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public function signIn(User $user): void
    {
        $this->logger->info('User {id} signed in', ['id' => $user->id]);
    }
}
```

For another channel, inject `LogManager`:

```php
$logs->channel('audit')->notice('Role changed', ['user' => $user->id, 'role' => 'admin']);
```

`LogManager::reset()` clears buffers and unique ids between jobs in
long-running workers.

## Channels

| Driver | Writes to | Options |
| --- | --- | --- |
| `stream` (default) | A file or stream | `path` (default `var/log/<channel>.log`), `permission`, `locking` |
| `daily` | One file per day, e.g. `app-2026-12-04.log` | `path`, `days` to keep (default 14, 0 keeps all), `permission`, `locking` |
| `stderr` | Standard error, for containers | |
| `syslog` | The system logger | `ident` (default the channel name) |
| `errorlog` | PHP's `error_log()` | |
| `null` | Nowhere | |
| `stack` | Every listed channel | `channels` |
| `custom` | Any Monolog handler | `handler`: a `HandlerInterface` class, built from the container, or instance |

Every channel accepts:

- `level`: the minimum level, default `debug`.
- `bubble`: whether records continue to the next handler in a stack, default `true`.
- `formatter`: `line` (the default) or `json`. Custom handlers keep their own
  formatter unless you set one.

Processors add data to every record. Use `uid`, `memory`, `introspection`,
`hostname` and `process_id`, or a `ProcessorInterface` class.

## Request logging

Set `requests` to a level (or `true` for `info`) to pipe
`RequestLoggingMiddleware`, or pipe it yourself:

```php
$app->pipe(RequestLoggingMiddleware::class);
```

Each request is logged as `{method} {path} {status} ({duration_ms} ms)`, with
`ip` in the context. Responses from 400 to 499 are logged as warnings and 500
and above as errors, unless the configured level is higher. Exceptions are
logged with the status they will get and then rethrown.

## Development

```shell
composer install
composer check   # tests, PHPStan, Psalm and coding standards
```

## License

MIT. See [LICENSE](LICENSE).
