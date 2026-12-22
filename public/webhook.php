<?php

declare(strict_types=1);

use StockSync\Config;
use StockSync\Database;
use StockSync\Log;
use StockSync\WebhookReceiver;

require __DIR__ . '/../vendor/autoload.php';

ini_set('display_errors', '0');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

try {
    $headers = [];
    foreach ($_SERVER as $name => $value) {
        if (str_starts_with($name, 'HTTP_')) {
            $headers[strtolower(str_replace('_', '-', substr($name, 5)))] = (string) $value;
        }
    }

    $receiver = new WebhookReceiver(
        Database::connect(),
        Config::get('SHOPIFY_WEBHOOK_SECRET'),
        Config::get('SHOPIFY_SHOP'),
    );
    http_response_code($receiver->receive((string) file_get_contents('php://input'), $headers));
} catch (Throwable $error) {
    Log::write('error', 'Webhook crashed', ['error' => $error->getMessage()]);
    http_response_code(500);   // Shopify will send it again
}
