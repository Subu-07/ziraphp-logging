<?php

declare(strict_types=1);

namespace ZiraPHP\Logging\Tests\Fixtures;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class TempDirectory
{
    /** @param array<string, string> $files Relative path => contents. */
    public static function create(array $files = []): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zira-logging-' . bin2hex(random_bytes(6));
        mkdir($path, 0o777, true);
        self::write($path, $files);

        return $path;
    }

    /** @param array<string, string> $files Relative path => contents. */
    public static function write(string $directory, array $files): void
    {
        foreach ($files as $name => $contents) {
            $file = $directory . DIRECTORY_SEPARATOR . $name;
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0o777, true);
            }
            file_put_contents($file, $contents);
        }
    }

    public static function remove(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if ($item instanceof SplFileInfo) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
        }
        rmdir($path);
    }
}
