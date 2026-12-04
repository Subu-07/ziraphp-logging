<?php

declare(strict_types=1);

namespace ZiraPHP\Logging;

use Monolog\Level;

/** @internal Reads a log level given as a PSR-3 name, a Monolog value or a Level. */
final class Levels
{
    public static function parse(mixed $level): ?Level
    {
        if ($level instanceof Level) {
            return $level;
        }
        if (is_int($level)) {
            return Level::tryFrom($level);
        }
        if (!is_string($level)) {
            return null;
        }
        foreach (Level::cases() as $case) {
            if (strcasecmp($case->name, $level) === 0) {
                return $case;
            }
        }

        return null;
    }
}
