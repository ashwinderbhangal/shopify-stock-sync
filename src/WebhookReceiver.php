<?php

declare(strict_types=1);

namespace StockSync;

use mysqli;
use mysqli_sql_exception;

/**
 * Checks a Shopify webhook and saves it. It does no stock work: Shopify expects an answer within seconds
 * and sends the webhook again if it does not get one. bin/process.php does the slow part later.
 */
final class WebhookReceiver
{
    private const TOPICS = ['orders/create', 'orders/cancelled'];

    public function __construct(
        private readonly mysqli $db,
        private readonly string $secret,
        private readonly string $shop,
    ) {
    }

    /**
     * @param array<string, string> $headers names in lower case
     * @return int the HTTP status to answer with
     */
    public function receive(string $body, array $headers): int
    {
        if (!$this->isSigned($body, $headers['x-shopify-hmac-sha256'] ?? '')) {
            Log::write('warning', 'Webhook refused: bad signature');
            return 401;
        }

        // The signature covers the body only, so the headers are checked on their own.
        $topic = $headers['x-shopify-topic'] ?? '';
        $webhookId = $headers['x-shopify-webhook-id'] ?? '';
        if (($headers['x-shopify-shop-domain'] ?? '') !== $this->shop || $webhookId === '') {
            Log::write('warning', 'Webhook refused: wrong shop or no id');
            return 400;
        }
        if (!in_array($topic, self::TOPICS, true)) {
            Log::write('info', 'Webhook ignored: topic not used', ['topic' => $topic]);
            return 200;   // an error here would only make Shopify send it again
        }

        $order = json_decode($body, true);
        if (!is_array($order) || !is_int($order['id'] ?? null)) {
            Log::write('error', 'Webhook refused: not an order', ['webhook_id' => $webhookId]);
            return 400;
        }

        $isNew = $this->save($webhookId, $topic, $order);
        Log::write('info', $isNew ? 'Webhook saved' : 'Webhook already saved', ['webhook_id' => $webhookId, 'topic' => $topic]);

        return 200;
    }

    private function isSigned(string $body, string $signature): bool
    {
        $expected = base64_encode(hash_hmac('sha256', $body, $this->secret, true));

        // An empty secret would let anyone sign a request. hash_equals() does not leak how much matched.
        return $this->secret !== '' && hash_equals($expected, $signature);
    }

    /**
     * Returns false when this webhook was already saved.
     *
     * @param array<string, mixed> $order
     */
    private function save(string $webhookId, string $topic, array $order): bool
    {
        // Keep only what stock needs. Names, addresses and emails never reach our database.
        $lines = array_map(
            static fn (array $line): array => [
                'id' => $line['id'] ?? null,
                'sku' => $line['sku'] ?? null,
                'quantity' => $line['quantity'] ?? null,
            ],
            array_filter($order['line_items'] ?? [], is_array(...)),
        );
        $payload = json_encode(['id' => $order['id'], 'line_items' => array_values($lines)], JSON_THROW_ON_ERROR);

        try {
            $this->db->execute_query(
                'INSERT INTO webhook_events (webhook_id, topic, payload) VALUES (?, ?, ?)',
                [$webhookId, $topic, $payload],
            );
        } catch (mysqli_sql_exception $error) {
            if ($error->getCode() === Database::DUPLICATE_KEY) {
                return false;
            }
            throw $error;
        }

        return true;
    }
}
