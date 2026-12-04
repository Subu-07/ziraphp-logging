<?php

declare(strict_types=1);

namespace ZiraPHP\Logging\Tests;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use PHPUnit\Framework\TestCase;
use Psr\Log\InvalidArgumentException;
use ZiraPHP\Logging\Exception\ConfigurationException;
use ZiraPHP\Logging\LoggerFactory;
use ZiraPHP\Logging\LogManager;

final class LogManagerTest extends TestCase
{
    private TestHandler $app;

    private TestHandler $audit;

    private LogManager $logs;

    protected function setUp(): void
    {
        $this->app = new TestHandler();
        $this->audit = new TestHandler();
        $this->logs = new LogManager(new LoggerFactory(), [
            'app' => ['driver' => 'custom', 'handler' => $this->app],
            'audit' => ['driver' => 'custom', 'handler' => $this->audit],
            5 => ['driver' => 'null'],
        ], 'app', ['uid']);
    }

    public function testLogsToTheDefaultChannel(): void
    {
        $this->logs->warning('Low disk: {free}', ['free' => '1 GB']);
        $this->logs->log('ERROR', 'Upper-case level');
        $this->logs->log(Level::Info, 'Monolog level');
        $this->logs->log(250, 'Numeric level');

        self::assertTrue($this->app->hasWarningThatContains('Low disk: 1 GB'));
        self::assertTrue($this->app->hasErrorThatContains('Upper-case level'));
        self::assertTrue($this->app->hasInfoThatContains('Monolog level'));
        self::assertTrue($this->app->hasNoticeThatContains('Numeric level'));
        self::assertFalse($this->audit->hasRecords(Level::Warning));
        self::assertSame('app', $this->logs->getDefaultChannel());
    }

    public function testReturnsChannels(): void
    {
        $audit = $this->logs->channel('audit');
        $audit->notice('Role changed');

        self::assertSame($audit, $this->logs->channel('audit'));
        self::assertSame($this->logs->channel(), $this->logs->channel('app'));
        self::assertSame('audit', $audit->getName());
        self::assertTrue($this->audit->hasNoticeThatContains('Role changed'));
        self::assertSame(['app', 'audit'], $this->logs->getChannelNames());
    }

    public function testResetsLoggers(): void
    {
        $this->logs->info('first');
        $first = $this->app->getRecords()[0]->extra['uid'] ?? null;
        $this->logs->reset();
        $this->logs->info('second');

        self::assertIsString($first);
        self::assertNotSame($first, $this->app->getRecords()[1]->extra['uid'] ?? null);
    }

    public function testRejectsUnknownLevels(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->logs->log('loud', 'x');
    }

    public function testRequiresTheDefaultChannel(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('The default log channel "main" is not configured.');

        new LogManager(new LoggerFactory(), ['app' => []], 'main');
    }

    public function testDefaultsToAnAppLogFile(): void
    {
        self::assertSame(['app'], (new LogManager())->getChannelNames());
    }
}
