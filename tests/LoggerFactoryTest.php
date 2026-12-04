<?php

declare(strict_types=1);

namespace ZiraPHP\Logging\Tests;

use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Handler\NullHandler;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\SyslogHandler;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Processor\MemoryUsageProcessor;
use Monolog\Processor\UidProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZiraPHP\Logging\Exception\ConfigurationException;
use ZiraPHP\Logging\LoggerFactory;
use ZiraPHP\Logging\Tests\Fixtures\CountingProcessor;
use ZiraPHP\Logging\Tests\Fixtures\TempDirectory;

final class LoggerFactoryTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = TempDirectory::create();
    }

    protected function tearDown(): void
    {
        TempDirectory::remove($this->directory);
    }

    public function testWritesToAFileWithPlaceholders(): void
    {
        $logger = (new LoggerFactory($this->directory))->create('app', ['app' => []]);
        $logger->info('User {id} signed in from {ip}', ['id' => 7, 'ip' => '10.0.0.1']);
        $logger->close();

        $contents = (string) file_get_contents($this->directory . '/var/log/app.log');
        self::assertMatchesRegularExpression(
            '~^\[\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{6}[+-]\d\d:\d\d\] app\.INFO: User 7 signed in from 10\.0\.0\.1 '
            . '\{"id":7,"ip":"10\.0\.0\.1"\}~',
            $contents,
        );
    }

    public function testWritesJsonAndFiltersByLevel(): void
    {
        $path = $this->directory . '/audit.json';
        $logger = (new LoggerFactory())->create('audit', [
            'audit' => ['driver' => 'stream', 'path' => $path, 'formatter' => 'json', 'level' => 'NOTICE'],
        ]);
        $logger->info('ignored');
        $logger->warning('Role changed', ['user' => 3]);
        $logger->close();

        $lines = file($path, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        self::assertCount(1, $lines);
        $record = json_decode($lines[0], true);
        self::assertIsArray($record);
        self::assertSame('Role changed', $record['message']);
        self::assertSame('WARNING', $record['level_name']);
        self::assertSame(['user' => 3], $record['context']);
    }

    public function testBuildsEveryDriver(): void
    {
        $factory = new LoggerFactory($this->directory);
        $channels = [
            'daily' => ['driver' => 'daily', 'days' => 3, 'level' => 400],
            'stderr' => ['driver' => 'stderr', 'level' => Level::Warning, 'bubble' => false],
            'syslog' => ['driver' => 'syslog', 'ident' => 'acme'],
            'errorlog' => ['driver' => 'errorlog'],
            'null' => ['driver' => 'null'],
            'stream' => ['driver' => 'stream', 'path' => 'php://memory', 'permission' => 0o640, 'locking' => true],
        ];

        $daily = $factory->create('daily', $channels)->getHandlers();
        self::assertCount(1, $daily);
        self::assertInstanceOf(RotatingFileHandler::class, $daily[0]);
        self::assertSame(Level::Error, $daily[0]->getLevel());

        $stderr = $factory->create('stderr', $channels)->getHandlers()[0];
        self::assertInstanceOf(StreamHandler::class, $stderr);
        self::assertSame('php://stderr', $stderr->getUrl());
        self::assertFalse($stderr->getBubble());

        self::assertInstanceOf(SyslogHandler::class, $factory->create('syslog', $channels)->getHandlers()[0]);
        self::assertInstanceOf(ErrorLogHandler::class, $factory->create('errorlog', $channels)->getHandlers()[0]);
        self::assertInstanceOf(NullHandler::class, $factory->create('null', $channels)->getHandlers()[0]);

        $stream = $factory->create('stream', $channels)->getHandlers()[0];
        self::assertInstanceOf(StreamHandler::class, $stream);
        self::assertSame('php://memory', $stream->getUrl());
    }

    public function testResolvesPaths(): void
    {
        $absolute = DIRECTORY_SEPARATOR === '\\' ? 'C:\\logs\\app.log' : '/var/log/app.log';
        $handler = (new LoggerFactory($this->directory))->create('a', ['a' => ['path' => $absolute]])->getHandlers()[0];
        self::assertInstanceOf(StreamHandler::class, $handler);
        self::assertSame($absolute, $handler->getUrl());

        $handler = (new LoggerFactory($this->directory . '/'))->create('a', ['a' => ['path' => 'logs/a.log']])
            ->getHandlers()[0];
        self::assertInstanceOf(StreamHandler::class, $handler);
        self::assertSame($this->directory . DIRECTORY_SEPARATOR . 'logs/a.log', $handler->getUrl());

        $handler = (new LoggerFactory())->create('a', ['a' => ['path' => 'logs/a.log']])->getHandlers()[0];
        self::assertInstanceOf(StreamHandler::class, $handler);
        // Monolog resolves a relative path against the working directory.
        self::assertStringEndsWith('logs/a.log', (string) $handler->getUrl());
        self::assertFalse(str_starts_with((string) $handler->getUrl(), $this->directory));
    }

    public function testStacksChannels(): void
    {
        $test = new TestHandler();
        $logger = (new LoggerFactory())->create('all', [
            'all' => ['driver' => 'stack', 'channels' => ['memory', 'nested']],
            'memory' => ['driver' => 'custom', 'handler' => $test],
            'nested' => ['driver' => 'stack', 'channels' => ['quiet']],
            'quiet' => ['driver' => 'null'],
        ]);

        self::assertSame('all', $logger->getName());
        self::assertCount(2, $logger->getHandlers());
        $logger->error('Disk full');
        self::assertTrue($test->hasErrorThatContains('Disk full'));
    }

    public function testDetectsStackLoops(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Log channel "a" includes itself: a > b > a.');

        (new LoggerFactory())->create('a', [
            'a' => ['driver' => 'stack', 'channels' => ['b']],
            'b' => ['driver' => 'stack', 'channels' => ['a']],
        ]);
    }

    public function testBuildsCustomHandlersWithTheResolver(): void
    {
        $test = new TestHandler();
        /** @var \ArrayObject<int, string> $requested */
        $requested = new \ArrayObject();
        $factory = new LoggerFactory('', static function (string $class) use ($test, $requested): mixed {
            $requested->append($class);

            return $class === TestHandler::class ? $test : new $class();
        });

        $logger = $factory->create('custom', [
            'custom' => ['driver' => 'custom', 'handler' => TestHandler::class, 'formatter' => 'json'],
        ], [CountingProcessor::class]);
        $logger->info('hello');

        self::assertSame([TestHandler::class, CountingProcessor::class], $requested->getArrayCopy());
        self::assertInstanceOf(JsonFormatter::class, $test->getFormatter());
        self::assertSame(1, $test->getRecords()[0]->extra['count'] ?? null);
    }

    public function testKeepsACustomHandlersFormatter(): void
    {
        $test = new TestHandler();
        $formatter = $test->getFormatter();

        (new LoggerFactory())->create('c', ['c' => ['driver' => 'custom', 'handler' => $test]]);

        self::assertSame($formatter, $test->getFormatter());
    }

    public function testAddsProcessors(): void
    {
        $test = new TestHandler();
        $logger = (new LoggerFactory())->create(
            'p',
            ['p' => ['driver' => 'custom', 'handler' => $test]],
            ['uid', new MemoryUsageProcessor(), 'hostname', 'process_id', 'introspection', 'memory'],
        );
        $logger->info('Placeholders {still} work', ['still' => 'still']);

        $record = $test->getRecords()[0];
        self::assertSame('Placeholders still work', $record->message);
        self::assertArrayHasKey('uid', $record->extra);
        self::assertArrayHasKey('memory_usage', $record->extra);
        self::assertArrayHasKey('hostname', $record->extra);
        self::assertArrayHasKey('process_id', $record->extra);
        self::assertArrayHasKey('class', $record->extra);
        self::assertCount(7, $logger->getProcessors());
        self::assertInstanceOf(UidProcessor::class, $logger->getProcessors()[5]);
    }

    /** @return iterable<string, array{array<array-key, mixed>, string}> */
    public static function invalidChannels(): iterable
    {
        yield 'missing' => [[], 'Log channel "x" is not configured.'];
        yield 'not an array' => [['x' => 'stream'], 'is not configured'];
        yield 'driver' => [['x' => ['driver' => 'mongo']], 'unknown driver'];
        yield 'level' => [['x' => ['level' => 'loud']], 'unknown level'];
        yield 'level int' => [['x' => ['level' => 123]], 'unknown level'];
        yield 'level type' => [['x' => ['level' => 1.5]], 'unknown level'];
        yield 'bubble' => [['x' => ['bubble' => 'yes']], '"bubble" must be true or false'];
        yield 'days' => [['x' => ['driver' => 'daily', 'days' => -1]], '"days" must be a positive integer'];
        yield 'permission' => [['x' => ['permission' => '0644']], '"permission" must be an integer'];
        yield 'path' => [['x' => ['path' => '']], '"path" must be a non-empty string'];
        yield 'formatter' => [['x' => ['formatter' => 'xml']], 'unknown formatter "xml"'];
        yield 'stack without channels' => [['x' => ['driver' => 'stack']], 'needs a list of "channels"'];
        yield 'stack channel name' => [['x' => ['driver' => 'stack', 'channels' => [1]]], 'not a name'];
        yield 'stack missing channel' => [['x' => ['driver' => 'stack', 'channels' => ['y']]], '"y" is not configured'];
        yield 'custom without handler' => [['x' => ['driver' => 'custom']], 'needs a "handler"'];
        yield 'custom wrong class' => [
            ['x' => ['driver' => 'custom', 'handler' => \stdClass::class]],
            'needs a "handler"',
        ];
        yield 'custom missing class' => [['x' => ['driver' => 'custom', 'handler' => 'App\\Nope']], 'does not exist'];
    }

    /** @param array<array-key, mixed> $channels */
    #[DataProvider('invalidChannels')]
    public function testRejectsInvalidChannels(array $channels, string $message): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($message);

        (new LoggerFactory($this->directory))->create('x', $channels);
    }

    public function testRejectsUnknownProcessors(): void
    {
        foreach (['geo', \stdClass::class, 5] as $processor) {
            try {
                (new LoggerFactory())->create('x', ['x' => ['driver' => 'null']], [$processor]);
                self::fail('Expected a ConfigurationException.');
            } catch (ConfigurationException $e) {
                self::assertStringContainsString('Unknown log processor', $e->getMessage());
            }
        }
    }
}
