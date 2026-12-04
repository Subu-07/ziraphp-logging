<?php

declare(strict_types=1);

namespace ZiraPHP\Logging\Tests;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LogLevel;
use RuntimeException;
use Throwable;
use ZiraPHP\Core\Http\Exception\HttpException;
use ZiraPHP\Logging\RequestLoggingMiddleware;

final class RequestLoggingMiddlewareTest extends TestCase
{
    private TestHandler $records;

    private Logger $logger;

    protected function setUp(): void
    {
        $this->records = new TestHandler();
        $this->logger = new Logger('http', [$this->records], [new PsrLogMessageProcessor()]);
    }

    private static function respond(int $status): RequestHandlerInterface
    {
        return new class ($status) implements RequestHandlerInterface {
            public function __construct(private readonly int $status)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new Psr17Factory())->createResponse($this->status);
            }
        };
    }

    private static function throwing(Throwable $exception): RequestHandlerInterface
    {
        return new class ($exception) implements RequestHandlerInterface {
            public function __construct(private readonly Throwable $exception)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw $this->exception;
            }
        };
    }

    public function testLogsEachRequest(): void
    {
        $middleware = new RequestLoggingMiddleware($this->logger);
        $request = new ServerRequest('GET', 'https://example.com/posts?page=2', [], null, '1.1', [
            'REMOTE_ADDR' => '203.0.113.9',
        ]);

        $response = $middleware->process($request, self::respond(200));

        self::assertSame(200, $response->getStatusCode());
        $record = $this->records->getRecords()[0];
        self::assertSame(Level::Info, $record->level);
        self::assertMatchesRegularExpression('~^GET /posts 200 \(\d+(\.\d)? ms\)$~', $record->message);
        self::assertSame('203.0.113.9', $record->context['ip']);
        self::assertSame(200, $record->context['status']);
        self::assertIsFloat($record->context['duration_ms']);
    }

    public function testRaisesTheLevelForErrors(): void
    {
        $middleware = new RequestLoggingMiddleware($this->logger, LogLevel::DEBUG);

        $middleware->process(new ServerRequest('GET', ''), self::respond(204));
        $middleware->process(new ServerRequest('POST', '/missing'), self::respond(404));
        $middleware->process(new ServerRequest('PUT', '/broken'), self::respond(503));

        $records = $this->records->getRecords();
        self::assertSame(Level::Debug, $records[0]->level);
        self::assertStringStartsWith('GET / 204', $records[0]->message);
        self::assertNull($records[0]->context['ip']);
        self::assertSame(Level::Warning, $records[1]->level);
        self::assertSame(Level::Error, $records[2]->level);
    }

    public function testNeverLowersTheConfiguredLevel(): void
    {
        (new RequestLoggingMiddleware($this->logger, LogLevel::CRITICAL))
            ->process(new ServerRequest('GET', '/missing'), self::respond(404));

        self::assertSame(Level::Critical, $this->records->getRecords()[0]->level);
    }

    public function testLogsAndRethrowsExceptions(): void
    {
        $middleware = new RequestLoggingMiddleware($this->logger);

        foreach ([[new RuntimeException('boom'), 500], [HttpException::notFound(), 404]] as [$exception, $status]) {
            try {
                $middleware->process(new ServerRequest('GET', '/x'), self::throwing($exception));
                self::fail('Expected the exception to be rethrown.');
            } catch (Throwable $e) {
                self::assertSame($exception, $e);
            }
        }

        $records = $this->records->getRecords();
        self::assertStringStartsWith('GET /x 500', $records[0]->message);
        self::assertSame(RuntimeException::class, $records[0]->context['exception_class']);
        self::assertSame(Level::Error, $records[0]->level);
        self::assertStringStartsWith('GET /x 404', $records[1]->message);
        self::assertSame(Level::Warning, $records[1]->level);
    }
}
