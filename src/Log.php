<?php

declare(strict_types=1);

namespace StockSync;

/** One JSON object per line in PHP's error log, easy to search. Never put customer details in $context. */
final class Log
{
    /** @param array<string, scalar|null> $context */
    public static function write(string $level, string $message, array $context = []): void
    {
        error_log(json_encode(
            ['level' => $level, 'message' => $message] + $context,
            JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        ));
    }
}
