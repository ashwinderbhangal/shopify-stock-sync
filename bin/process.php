<?php

declare(strict_types=1);

// Run every minute from cron: * * * * * php /path/to/bin/process.php

use StockSync\Database;
use StockSync\Log;
use StockSync\OrderStock;
use StockSync\Worker;

require __DIR__ . '/../vendor/autoload.php';

try {
    $db = Database::connect();

    // Only one worker at a time. MySQL frees the lock by itself if this process dies.
    $lock = $db->query("SELECT GET_LOCK(CONCAT(DATABASE(), '.worker'), 0)")->fetch_column();
    if ((int) $lock !== 1) {
        Log::write('info', 'Another worker is still running');
        exit(0);
    }

    $result = (new Worker($db, new OrderStock($db)))->run();
    echo "Done: {$result['done']}, errors: {$result['errors']}\n";
    exit($result['errors'] > 0 ? 1 : 0);
} catch (Throwable $error) {
    Log::write('error', 'Worker crashed', ['error' => $error->getMessage()]);
    exit(1);
}
