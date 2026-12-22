<?php

declare(strict_types=1);

use StockSync\Database;
use StockSync\Migrator;

require __DIR__ . '/../vendor/autoload.php';

$ran = (new Migrator(Database::connect(), __DIR__ . '/../migrations'))->run();
echo $ran === [] ? "Nothing to run\n" : 'Ran: ' . implode(', ', $ran) . "\n";
