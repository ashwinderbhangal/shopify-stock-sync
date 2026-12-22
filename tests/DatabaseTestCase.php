<?php

declare(strict_types=1);

namespace StockSync\Tests;

use mysqli;
use PHPUnit\Framework\TestCase;
use StockSync\Config;
use StockSync\Database;
use StockSync\Migrator;
use StockSync\OrderStock;
use StockSync\WebhookReceiver;
use StockSync\Worker;

/** These tests use a real database: the unique keys and transactions are what is being tested. */
abstract class DatabaseTestCase extends TestCase
{
    protected const SECRET = 'test-secret';
    protected const SHOP = 'demo.myshopify.com';

    protected mysqli $db;

    protected function setUp(): void
    {
        if (!str_ends_with(Config::get('DB_NAME'), '_test')) {
            self::fail('These tests empty the database, so DB_NAME must end with _test');
        }

        ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');   // keep test output clean
        $this->db = Database::connect();
        (new Migrator($this->db, __DIR__ . '/../migrations'))->run();
        foreach (['stock_movements', 'shop_orders', 'webhook_events', 'products'] as $table) {
            $this->db->query("DELETE FROM $table");
        }
        $this->db->query("INSERT INTO products (sku, name, on_hand) VALUES ('SW-24', '24 port switch', 10), ('AP-1', 'Access point', 5)");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** Sends a correctly signed webhook, with $changes replacing any header. */
    protected function send(string $topic, string $webhookId, array $order, array $changes = []): int
    {
        $body = json_encode($order);

        return (new WebhookReceiver($this->db, self::SECRET, self::SHOP))->receive($body, $changes + [
            'x-shopify-hmac-sha256' => base64_encode(hash_hmac('sha256', $body, self::SECRET, true)),
            'x-shopify-shop-domain' => self::SHOP,
            'x-shopify-topic' => $topic,
            'x-shopify-webhook-id' => $webhookId,
        ]);
    }

    /** @return array{done: int, errors: int} */
    protected function work(): array
    {
        return (new Worker($this->db, new OrderStock($this->db)))->run();
    }

    protected function order(int $id, array ...$lines): array
    {
        $items = [];
        foreach ($lines as $i => [$sku, $quantity]) {
            $items[] = ['id' => $id * 100 + $i, 'sku' => $sku, 'quantity' => $quantity];
        }

        return ['id' => $id, 'email' => 'buyer@example.com', 'line_items' => $items];
    }

    protected function onHand(string $sku): int
    {
        return (int) $this->db->execute_query('SELECT on_hand FROM products WHERE sku = ?', [$sku])->fetch_column();
    }

    protected function value(string $sql): mixed
    {
        return $this->db->query($sql)->fetch_column();
    }
}
