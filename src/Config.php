<?php

declare(strict_types=1);

namespace StockSync;

use RuntimeException;

/** Settings come from real environment variables first, then from the .env file. */
final class Config
{
    /** @var array<string, string>|null */
    private static ?array $file = null;

    public static function get(string $name): string
    {
        $value = getenv($name);
        if ($value !== false) {
            return $value;
        }

        self::$file ??= self::readFile(dirname(__DIR__) . '/.env');

        return self::$file[$name] ?? throw new RuntimeException("Missing setting: $name");
    }

    /** @return array<string, string> */
    private static function readFile(string $path): array
    {
        return is_file($path) ? (parse_ini_file($path, false, INI_SCANNER_RAW) ?: []) : [];
    }
}
