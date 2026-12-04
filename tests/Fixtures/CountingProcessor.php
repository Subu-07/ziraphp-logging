<?php

declare(strict_types=1);

namespace ZiraPHP\Logging\Tests\Fixtures;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

final class CountingProcessor implements ProcessorInterface
{
    private int $count = 0;

    public function __invoke(LogRecord $record): LogRecord
    {
        $record->extra['count'] = ++$this->count;

        return $record;
    }
}
