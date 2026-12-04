<?php

declare(strict_types=1);

namespace ZiraPHP\Logging\Tests;

use Monolog\Handler\StreamHandler;
use Monolog\Handler\TestHandler;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ZiraPHP\Core\Application;
use ZiraPHP\Logging\Exception\ConfigurationException;
use ZiraPHP\Logging\LoggerFactory;
use ZiraPHP\Logging\LoggingServiceProvider;
use ZiraPHP\Logging\LogManager;
use ZiraPHP\Logging\RequestLoggingMiddleware;
use ZiraPHP\ServiceProvider\Config\ConfigInterface;
use ZiraPHP\ServiceProvider\Config\Repository;

final class LoggingServiceProviderTest extends TestCase
{
    public function testBindsTheLogger(): void
    {
        $application = new Application('/srv/app');
        $application->register(new LoggingServiceProvider());
        $application->boot();
        $container = $application->getContainer();

        $logs = $container->get(LogManager::class);
        self::assertInstanceOf(LogManager::class, $logs);
        self::assertSame($logs, $container->get(LoggerInterface::class));
        self::assertInstanceOf(LoggerFactory::class, $container->get(LoggerFactory::class));
        self::assertInstanceOf(RequestLoggingMiddleware::class, $container->get(RequestLoggingMiddleware::class));

        $handler = $logs->channel()->getHandlers()[0];
        self::assertInstanceOf(StreamHandler::class, $handler);
        self::assertSame(
            str_replace('\\', '/', $application->basePath('var/log/app.log')),
            str_replace('\\', '/', (string) $handler->getUrl()),
        );
    }

    public function testReadsTheLoggingConfigurationAndLogsRequests(): void
    {
        $handler = new TestHandler();
        $application = new Application('/srv/app');
        $application->getContainer()->set(TestHandler::class, $handler);
        $application->getContainer()->set(ConfigInterface::class, new Repository([
            'logging' => [
                'default' => 'main',
                'channels' => ['main' => ['driver' => 'custom', 'handler' => TestHandler::class]],
                'processors' => ['uid'],
                'requests' => 'notice',
            ],
        ]));
        $application->getRouter()->get('/', static fn (): string => 'home');
        $application->register(new LoggingServiceProvider());

        $application->handle(new ServerRequest('GET', '/'));
        $application->handle(new ServerRequest('GET', '/missing'));

        self::assertTrue($handler->hasNoticeThatContains('GET / 200'));
        self::assertTrue($handler->hasWarningThatContains('GET /missing 404'));
        self::assertArrayHasKey('uid', $handler->getRecords()[0]->extra);
    }

    public function testRequestLoggingCanBeSwitchedOnWithTrue(): void
    {
        $handler = new TestHandler();
        $application = new Application('/srv/app');
        $application->register(new LoggingServiceProvider([
            'channels' => ['app' => ['driver' => 'custom', 'handler' => $handler]],
            'requests' => true,
        ]));

        $application->handle(new ServerRequest('GET', '/nowhere'));

        self::assertTrue($handler->hasWarningThatContains('GET /nowhere 404'));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidConfigurations(): iterable
    {
        yield 'channels' => [['channels' => 'app']];
        yield 'default' => [['default' => 5]];
        yield 'processors' => [['processors' => 'uid']];
        yield 'missing default' => [['default' => 'main']];
    }

    /** @param array<string, mixed> $config */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidConfigurations')]
    public function testRejectsInvalidConfiguration(array $config): void
    {
        $application = new Application('/srv/app');
        $application->register(new LoggingServiceProvider($config));

        $this->expectException(ConfigurationException::class);

        $application->getContainer()->get(LoggerInterface::class);
    }

    public function testRejectsAnInvalidRequestLevel(): void
    {
        foreach (['loud', 5] as $requests) {
            $application = new Application('/srv/app');
            $application->register(new LoggingServiceProvider(['requests' => $requests]));

            try {
                $application->boot();
                self::fail('Expected a ConfigurationException.');
            } catch (ConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRejectsANonArrayConfiguration(): void
    {
        $application = new Application('/srv/app');
        $application->getContainer()->set(ConfigInterface::class, new Repository(['logging' => 'on']));
        $application->register(new LoggingServiceProvider());

        $this->expectException(ConfigurationException::class);

        $application->getContainer()->get(LogManager::class);
    }

    public function testIsDiscoverable(): void
    {
        $composer = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true);

        self::assertIsArray($composer);
        $extra = $composer['extra'] ?? null;
        self::assertIsArray($extra);
        $ziraphp = $extra['ziraphp'] ?? null;
        self::assertIsArray($ziraphp);
        self::assertSame([LoggingServiceProvider::class], $ziraphp['providers'] ?? null);
    }
}
