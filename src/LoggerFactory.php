<?php

declare(strict_types=1);

namespace ZiraPHP\Logging;

use Closure;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\Handler\HandlerInterface;
use Monolog\Handler\NullHandler;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\SyslogHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\Processor\HostnameProcessor;
use Monolog\Processor\IntrospectionProcessor;
use Monolog\Processor\MemoryUsageProcessor;
use Monolog\Processor\ProcessIdProcessor;
use Monolog\Processor\ProcessorInterface;
use Monolog\Processor\PsrLogMessageProcessor;
use Monolog\Processor\UidProcessor;
use ReflectionClass;
use ZiraPHP\Logging\Exception\ConfigurationException;

/**
 * Builds Monolog loggers from channel configuration:
 *
 *     [
 *         'app' => ['driver' => 'daily', 'path' => 'var/log/app.log', 'days' => 14, 'level' => 'info'],
 *         'audit' => ['driver' => 'stream', 'path' => 'var/log/audit.log', 'formatter' => 'json'],
 *         'console' => ['driver' => 'stderr', 'level' => 'warning'],
 *         'everything' => ['driver' => 'stack', 'channels' => ['app', 'console']],
 *         'slack' => ['driver' => 'custom', 'handler' => App\Logging\SlackHandler::class],
 *     ]
 *
 * Drivers: stream, daily, stderr, syslog, errorlog, null, stack and custom.
 * Every channel accepts "level" (default "debug"), "bubble" and
 * "formatter" ("line" or "json"). Relative paths are resolved against the
 * base path. Message placeholders such as "{user}" are filled from the context.
 */
final class LoggerFactory
{
    public const DRIVERS = ['stream', 'daily', 'stderr', 'syslog', 'errorlog', 'null', 'stack', 'custom'];

    public const PROCESSORS = [
        'memory' => MemoryUsageProcessor::class,
        'introspection' => IntrospectionProcessor::class,
        'uid' => UidProcessor::class,
        'hostname' => HostnameProcessor::class,
        'process_id' => ProcessIdProcessor::class,
    ];

    /** @var Closure(string): mixed */
    private readonly Closure $resolver;

    /**
     * @param (Closure(string): mixed)|null $resolver Builds custom handler and processor classes,
     *                                               e.g. from the container. Defaults to "new $class()".
     */
    public function __construct(private readonly string $basePath = '', ?Closure $resolver = null)
    {
        $this->resolver = $resolver ?? static function (string $class): mixed {
            if (!class_exists($class)) {
                throw new ConfigurationException(sprintf('Class "%s" does not exist.', $class));
            }

            return (new ReflectionClass($class))->newInstance();
        };
    }

    /**
     * @param array<array-key, mixed> $channels Channel name => configuration.
     * @param array<array-key, mixed> $processors Names from PROCESSORS, classes or instances, added to every record.
     */
    public function create(string $name, array $channels, array $processors = []): Logger
    {
        $logger = new Logger($name, $this->handlers($name, $channels, []));
        $logger->pushProcessor(new PsrLogMessageProcessor());
        foreach ($processors as $processor) {
            $logger->pushProcessor($this->processor($processor));
        }

        return $logger;
    }

    /**
     * @param array<array-key, mixed> $channels
     * @param list<string> $stack Channels being built, to detect loops.
     * @return list<HandlerInterface>
     */
    private function handlers(string $name, array $channels, array $stack): array
    {
        $config = $channels[$name] ?? null;
        if (!is_array($config)) {
            throw new ConfigurationException(sprintf('Log channel "%s" is not configured.', $name));
        }
        if (in_array($name, $stack, true)) {
            throw new ConfigurationException(sprintf(
                'Log channel "%s" includes itself: %s.',
                $name,
                implode(' > ', [...$stack, $name]),
            ));
        }

        $driver = $config['driver'] ?? 'stream';
        if (!is_string($driver) || !in_array($driver, self::DRIVERS, true)) {
            throw new ConfigurationException(sprintf(
                'Log channel "%s" has an unknown driver; use %s.',
                $name,
                implode(', ', self::DRIVERS),
            ));
        }
        if ($driver === 'stack') {
            return $this->stack($name, $config, $channels, [...$stack, $name]);
        }

        $level = self::level($name, $config);
        $bubble = self::bool($name, $config, 'bubble', true);
        $handler = match ($driver) {
            'stream' => new StreamHandler(
                $this->path($name, $config),
                $level,
                $bubble,
                self::permission($name, $config),
                self::bool($name, $config, 'locking', false),
            ),
            'daily' => new RotatingFileHandler(
                $this->path($name, $config),
                self::int($name, $config, 'days', 14),
                $level,
                $bubble,
                self::permission($name, $config),
                self::bool($name, $config, 'locking', false),
            ),
            'stderr' => new StreamHandler('php://stderr', $level, $bubble),
            'syslog' => new SyslogHandler(self::string($name, $config, 'ident') ?? $name, LOG_USER, $level, $bubble),
            'errorlog' => new ErrorLogHandler(ErrorLogHandler::OPERATING_SYSTEM, $level, $bubble),
            'null' => new NullHandler($level),
            default => $this->custom($name, $config),
        };

        $formatter = self::string($name, $config, 'formatter');
        if ($handler instanceof FormattableHandlerInterface && ($formatter !== null || $driver !== 'custom')) {
            $format = $formatter ?? 'line';
            $handler->setFormatter(match ($format) {
                'line' => new LineFormatter(null, 'Y-m-d H:i:s.uP', true, true),
                'json' => new JsonFormatter(),
                default => throw new ConfigurationException(sprintf(
                    'Log channel "%s" has an unknown formatter "%s"; use "line" or "json".',
                    $name,
                    $format,
                )),
            });
        }

        return [$handler];
    }

    /**
     * @param array<array-key, mixed> $config
     * @param array<array-key, mixed> $channels
     * @param list<string> $stack
     * @return list<HandlerInterface>
     */
    private function stack(string $name, array $config, array $channels, array $stack): array
    {
        $names = $config['channels'] ?? null;
        if (!is_array($names) || $names === []) {
            throw new ConfigurationException(sprintf('Stack channel "%s" needs a list of "channels".', $name));
        }

        $handlers = [];
        foreach ($names as $channel) {
            if (!is_string($channel)) {
                throw new ConfigurationException(
                    sprintf('Stack channel "%s" lists a channel that is not a name.', $name),
                );
            }
            array_push($handlers, ...$this->handlers($channel, $channels, $stack));
        }

        return $handlers;
    }

    /** @param array<array-key, mixed> $config */
    private function custom(string $name, array $config): HandlerInterface
    {
        $handler = $config['handler'] ?? null;
        $instance = is_string($handler) && $handler !== '' ? ($this->resolver)($handler) : $handler;
        if (!$instance instanceof HandlerInterface) {
            throw new ConfigurationException(sprintf(
                'Custom log channel "%s" needs a "handler" implementing %s.',
                $name,
                HandlerInterface::class,
            ));
        }

        return $instance;
    }

    private function processor(mixed $processor): ProcessorInterface
    {
        if (is_string($processor) && isset(self::PROCESSORS[$processor])) {
            $processor = self::PROCESSORS[$processor];
        }
        $instance = is_string($processor) && class_exists($processor) ? ($this->resolver)($processor) : $processor;
        if ($instance instanceof ProcessorInterface) {
            return $instance;
        }

        throw new ConfigurationException(sprintf(
            'Unknown log processor "%s"; use %s or a ProcessorInterface class.',
            is_string($processor) ? $processor : get_debug_type($processor),
            implode(', ', array_keys(self::PROCESSORS)),
        ));
    }

    /** @param array<array-key, mixed> $config */
    private function path(string $name, array $config): string
    {
        $path = self::string($name, $config, 'path') ?? 'var/log/' . $name . '.log';
        $absolute = str_starts_with($path, '/') || str_starts_with($path, '\\')
            || preg_match('~^([A-Za-z]:[/\\\\]|[a-z][a-z0-9+.-]*://)~i', $path) === 1;
        if ($absolute || $this->basePath === '') {
            return $path;
        }

        return rtrim($this->basePath, '/\\') . DIRECTORY_SEPARATOR . $path;
    }

    /** @param array<array-key, mixed> $config */
    private static function level(string $name, array $config): Level
    {
        $level = Levels::parse($config['level'] ?? 'debug');
        if ($level !== null) {
            return $level;
        }

        throw new ConfigurationException(sprintf(
            'Log channel "%s" has an unknown level; use debug, info, notice, warning, error, critical, alert '
            . 'or emergency.',
            $name,
        ));
    }

    /** @param array<array-key, mixed> $config */
    private static function permission(string $name, array $config): ?int
    {
        $permission = $config['permission'] ?? null;
        if ($permission !== null && !is_int($permission)) {
            throw new ConfigurationException(
                sprintf('Log channel "%s": "permission" must be an integer such as 0644.', $name),
            );
        }

        return $permission;
    }

    /** @param array<array-key, mixed> $config */
    private static function bool(string $name, array $config, string $key, bool $default): bool
    {
        $value = $config[$key] ?? $default;
        if (!is_bool($value)) {
            throw new ConfigurationException(sprintf('Log channel "%s": "%s" must be true or false.', $name, $key));
        }

        return $value;
    }

    /** @param array<array-key, mixed> $config */
    private static function int(string $name, array $config, string $key, int $default): int
    {
        $value = $config[$key] ?? $default;
        if (!is_int($value) || $value < 0) {
            throw new ConfigurationException(
                sprintf('Log channel "%s": "%s" must be a positive integer.', $name, $key),
            );
        }

        return $value;
    }

    /** @param array<array-key, mixed> $config */
    private static function string(string $name, array $config, string $key): ?string
    {
        $value = $config[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || $value === '') {
            throw new ConfigurationException(
                sprintf('Log channel "%s": "%s" must be a non-empty string.', $name, $key),
            );
        }

        return $value;
    }
}
