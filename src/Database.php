<?php

declare(strict_types=1);

namespace StockSync;

use mysqli;
use Throwable;

final class Database
{
    public const DUPLICATE_KEY = 1062;

    public static function connect(): mysqli
    {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

        $db = new mysqli(
            Config::get('DB_HOST'),
            Config::get('DB_USER'),
            Config::get('DB_PASSWORD'),
            Config::get('DB_NAME'),
            (int) Config::get('DB_PORT'),
        );
        $db->set_charset('utf8mb4');
        // Without strict mode MySQL cuts long values short instead of raising an error.
        $db->query("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");

        return $db;
    }

    /** Runs $work in a transaction. Any exception undoes all of it. */
    public static function transaction(mysqli $db, callable $work): void
    {
        $db->begin_transaction();
        try {
            $work();
            $db->commit();
        } catch (Throwable $error) {
            $db->rollback();
            throw $error;
        }
    }
}
