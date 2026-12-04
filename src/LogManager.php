<?php

declare(strict_types=1);

namespace ZiraPHP\Logging;

use Monolog\Logger;
use Psr\Log\InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\LoggerTrait;
use Stringable;
use ZiraPHP\Logging\Exception\ConfigurationException;

/**
 * The application's logger. Logs to the default channel; channel() returns
 * any other configured channel. Channels are built on first use.
 *
 *     $logger->info('User {id} signed in', ['id' => $user->id]);
 *     $logs->channel('audit')->notice('Role changed', ['user' => $user->id]);
 */
final class LogManager implements LoggerInterface
{
    use LoggerTrait;

    public const DEFAULT_CHANNELS = [
        'app' => ['driver' => 'stream', 'path' => 'var/log/app.log'],
    ];

    /** @var array<array-key, mixed> */
    private readonly array $channels;

    /** @var array<string, Logger> */
    private array $loggers = [];

    /**
     * @param array<array-key, mixed> $channels Channel name => configuration; see LoggerFactory.
     * @param array<array-key, mixed> $processors Added to every channel.
     */
    public function __construct(
        private readonly LoggerFactory $factory = new LoggerFactory(),
        array $channels = self::DEFAULT_CHANNELS,
        private readonly string $default = 'app',
        private readonly array $processors = [],
    ) {
        if (!isset($channels[$default])) {
            throw new ConfigurationException(sprintf('The default log channel "%s" is not configured.', $default));
        }
        $this->channels = $channels;
    }

    public function channel(?string $name = null): Logger
    {
        $name ??= $this->default;

        return $this->loggers[$name] ??= $this->factory->create($name, $this->channels, $this->processors);
    }

    public function getDefaultChannel(): string
    {
        return $this->default;
    }

    /** @return list<string> */
    public function getChannelNames(): array
    {
        $names = [];
        foreach (array_keys($this->channels) as $name) {
            if (is_string($name)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /** Clear buffers and unique ids between jobs or requests in long-running workers. */
    public function reset(): void
    {
        foreach ($this->loggers as $logger) {
            $logger->reset();
        }
    }

    /** @param array<array-key, mixed> $context */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $parsed = Levels::parse($level);
        if ($parsed === null) {
            throw new InvalidArgumentException(sprintf('Unknown log level "%s".', get_debug_type($level)));
        }
        $this->channel()->log($parsed, $message, $context);
    }
}
