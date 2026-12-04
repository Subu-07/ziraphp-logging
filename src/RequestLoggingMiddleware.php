<?php

declare(strict_types=1);

namespace ZiraPHP\Logging;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Throwable;
use ZiraPHP\Core\Http\Exception\HttpException;

/**
 * Logs one line per request, e.g. "GET /posts 200 (12.4 ms)". Responses with
 * status 500 and above are logged as errors and 400-499 as warnings when
 * $level is lower. Requests that throw are logged with the status they will
 * get, and the exception is rethrown.
 */
final class RequestLoggingMiddleware implements MiddlewareInterface
{
    public const MESSAGE = '{method} {path} {status} ({duration_ms} ms)';

    private const SEVERITY = [
        LogLevel::DEBUG => 0,
        LogLevel::INFO => 1,
        LogLevel::NOTICE => 2,
        LogLevel::WARNING => 3,
        LogLevel::ERROR => 4,
        LogLevel::CRITICAL => 5,
        LogLevel::ALERT => 6,
        LogLevel::EMERGENCY => 7,
    ];

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly string $level = LogLevel::INFO,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $start = self::now();
        try {
            $response = $handler->handle($request);
        } catch (Throwable $e) {
            $status = $e instanceof HttpException ? $e->getStatusCode() : 500;
            $this->write($request, $status, $start, ['exception_class' => $e::class]);

            throw $e;
        }

        $this->write($request, $response->getStatusCode(), $start, []);

        return $response;
    }

    /** @param array<string, mixed> $extra */
    private function write(ServerRequestInterface $request, int $status, float $start, array $extra): void
    {
        $server = $request->getServerParams();
        $context = [
            'method' => $request->getMethod(),
            'path' => $request->getUri()->getPath() === '' ? '/' : $request->getUri()->getPath(),
            'status' => $status,
            'duration_ms' => round((self::now() - $start) / 1e6, 1),
            'ip' => is_string($server['REMOTE_ADDR'] ?? null) ? $server['REMOTE_ADDR'] : null,
        ] + $extra;

        $this->logger->log($this->levelFor($status), self::MESSAGE, $context);
    }

    private static function now(): float
    {
        return (float) hrtime(true);
    }

    private function levelFor(int $status): string
    {
        $level = match (true) {
            $status >= 500 => LogLevel::ERROR,
            $status >= 400 => LogLevel::WARNING,
            default => $this->level,
        };

        return (self::SEVERITY[$level] ?? 0) >= (self::SEVERITY[$this->level] ?? 0) ? $level : $this->level;
    }
}
