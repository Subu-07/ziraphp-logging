<?php

declare(strict_types=1);

namespace ZiraPHP\Logging;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use ZiraPHP\Interfaces\ApplicationInterface;
use ZiraPHP\Interfaces\Container\ContainerInterface;
use ZiraPHP\Interfaces\Container\ServiceProviderInterface;
use ZiraPHP\Logging\Exception\ConfigurationException;
use ZiraPHP\ServiceProvider\Config\ConfigInterface;

/**
 * Registers logging in a ZiraPHP application.
 *
 * Configuration comes from the constructor, or from the "logging" key of
 * ziraphp/service-provider's configuration (config/logging.php):
 *
 *     [
 *         'default' => 'app',
 *         'channels' => ['app' => ['driver' => 'daily', 'path' => 'var/log/app.log']],
 *         'processors' => ['uid'],
 *         'requests' => 'info',   // log every request at this level; false (default) to turn off
 *     ]
 *
 * Binds LogManager and PSR-3's LoggerInterface (the default channel).
 */
final class LoggingServiceProvider implements ServiceProviderInterface
{
    /** @param array<string, mixed>|null $config Overrides the "logging" configuration. */
    public function __construct(private readonly ?array $config = null)
    {
    }

    public function register(ContainerInterface $container): void
    {
        $container->singleton(LoggerFactory::class, static function (ContainerInterface $c): LoggerFactory {
            return new LoggerFactory(self::basePath($c), static fn (string $class): mixed => $c->get($class));
        });
        $container->singleton(LogManager::class, function (ContainerInterface $c): LogManager {
            $config = $this->config($c);
            $channels = $config['channels'] ?? LogManager::DEFAULT_CHANNELS;
            $default = $config['default'] ?? 'app';
            $processors = $config['processors'] ?? [];
            if (!is_array($channels) || !is_string($default) || !is_array($processors)) {
                throw new ConfigurationException(
                    '"channels" and "processors" must be arrays and "default" a channel name.',
                );
            }
            $factory = $c->get(LoggerFactory::class);
            if (!$factory instanceof LoggerFactory) {
                throw new ConfigurationException('The container\'s LoggerFactory entry is not a LoggerFactory.');
            }

            return new LogManager($factory, $channels, $default, $processors);
        });
        $container->singleton(LoggerInterface::class, LogManager::class);
        $container->singleton(RequestLoggingMiddleware::class, function (
            ContainerInterface $c,
        ): RequestLoggingMiddleware {
            $logger = $c->get(LoggerInterface::class);
            if (!$logger instanceof LoggerInterface) {
                throw new ConfigurationException('The container\'s LoggerInterface entry is not a PSR-3 logger.');
            }

            return new RequestLoggingMiddleware($logger, $this->requestLevel($c) ?? LogLevel::INFO);
        });
    }

    public function boot(ApplicationInterface $application): void
    {
        if ($this->requestLevel($application->getContainer()) !== null) {
            $application->pipe(RequestLoggingMiddleware::class);
        }
    }

    private function requestLevel(ContainerInterface $container): ?string
    {
        $requests = $this->config($container)['requests'] ?? false;
        if ($requests === false) {
            return null;
        }
        if ($requests === true) {
            return LogLevel::INFO;
        }
        $levels = [
            LogLevel::DEBUG, LogLevel::INFO, LogLevel::NOTICE, LogLevel::WARNING,
            LogLevel::ERROR, LogLevel::CRITICAL, LogLevel::ALERT, LogLevel::EMERGENCY,
        ];
        if (!is_string($requests) || !in_array($requests, $levels, true)) {
            throw new ConfigurationException('"requests" must be false, true or a log level such as "info".');
        }

        return $requests;
    }

    /** @return array<string, mixed> */
    private function config(ContainerInterface $container): array
    {
        if ($this->config !== null) {
            return $this->config;
        }
        if (!$container->has(ConfigInterface::class)) {
            return [];
        }
        $config = $container->get(ConfigInterface::class);
        if (!$config instanceof ConfigInterface) {
            return [];
        }
        $logging = $config->get('logging', []);
        if (!is_array($logging)) {
            throw new ConfigurationException('The "logging" configuration must be an array.');
        }

        /** @var array<string, mixed> $logging */
        return $logging;
    }

    private static function basePath(ContainerInterface $container): string
    {
        if (!$container->has(ApplicationInterface::class)) {
            return '';
        }
        $application = $container->get(ApplicationInterface::class);

        return $application instanceof ApplicationInterface ? $application->basePath() : '';
    }
}
