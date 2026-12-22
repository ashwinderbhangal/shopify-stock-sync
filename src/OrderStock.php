<?php

declare(strict_types=1);

namespace StockSync;

use mysqli;
use UnexpectedValueException;

/** Changes stock for one order. The caller must wrap each call in a transaction. */
final class OrderStock
{
    public function __construct(private readonly mysqli $db)
    {
    }

    /** @param array{id: int, line_items: list<array{id: mixed, sku: mixed, quantity: mixed}>} $order */
    public function orderCreated(array $order): void
    {
        // Already here: sent twice under two webhook ids, or its cancellation arrived first.
        if ($this->orderStatus($order['id']) !== null) {
            return;
        }

        $this->db->execute_query(
            "INSERT INTO shop_orders (shopify_order_id, status) VALUES (?, 'open')",
            [$order['id']],
        );

        $notes = [];
        foreach ($order['line_items'] as $line) {
            $note = $this->sell($order['id'], $line);
            if ($note !== null) {
                $notes[] = $note;
            }
        }

        if ($notes !== []) {
            $this->db->execute_query(
                'UPDATE shop_orders SET review_note = ? WHERE shopify_order_id = ?',
                [mb_substr(implode('; ', $notes), 0, 500), $order['id']],
            );
        }
    }

    public function orderCancelled(int $orderId): void
    {
        $status = $this->orderStatus($orderId);
        if ($status === 'cancelled') {
            return;
        }
        if ($status === null) {
            // Webhooks can arrive in any order. Remember the cancellation, so the late "create" takes no stock.
            $this->db->execute_query(
                "INSERT INTO shop_orders (shopify_order_id, status) VALUES (?, 'cancelled')",
                [$orderId],
            );
            return;
        }

        // Give back what we really took, not what the webhook says: a line with an unknown SKU took nothing.
        $sales = $this->db->execute_query(
            "SELECT product_id, line_item_id, quantity FROM stock_movements WHERE shopify_order_id = ? AND reason = 'sale'",
            [$orderId],
        )->fetch_all(MYSQLI_ASSOC);

        foreach ($sales as $sale) {
            $this->move((int) $sale['product_id'], $orderId, (int) $sale['line_item_id'], 'cancel', -(int) $sale['quantity']);
        }

        $this->db->execute_query("UPDATE shop_orders SET status = 'cancelled' WHERE shopify_order_id = ?", [$orderId]);
    }

    /**
     * Takes stock for one line. Returns a note when a person should check it.
     *
     * @param array{id: mixed, sku: mixed, quantity: mixed} $line
     */
    private function sell(int $orderId, array $line): ?string
    {
        if (!is_int($line['id']) || !is_int($line['quantity']) || $line['quantity'] < 1) {
            throw new UnexpectedValueException("Order $orderId has a line without a valid id or quantity");
        }

        $sku = trim((string) $line['sku']);
        if ($sku === '') {
            return "line {$line['id']} has no SKU";
        }

        // FOR UPDATE: nobody else can change this product until our transaction ends.
        $product = $this->db->execute_query(
            'SELECT id, on_hand FROM products WHERE sku = ? FOR UPDATE',
            [$sku],
        )->fetch_assoc();
        if ($product === null) {
            return "unknown SKU $sku";
        }

        $this->move((int) $product['id'], $orderId, $line['id'], 'sale', -$line['quantity']);

        // The customer has already paid, so the sale is recorded even when we are short.
        $left = (int) $product['on_hand'] - $line['quantity'];

        return $left < 0 ? "oversold $sku, stock is now $left" : null;
    }

    private function move(int $productId, int $orderId, int $lineItemId, string $reason, int $quantity): void
    {
        $this->db->execute_query(
            'INSERT INTO stock_movements (product_id, shopify_order_id, line_item_id, reason, quantity) VALUES (?, ?, ?, ?, ?)',
            [$productId, $orderId, $lineItemId, $reason, $quantity],
        );
        $this->db->execute_query('UPDATE products SET on_hand = on_hand + ? WHERE id = ?', [$quantity, $productId]);
    }

    private function orderStatus(int $orderId): ?string
    {
        $row = $this->db->execute_query(
            'SELECT status FROM shop_orders WHERE shopify_order_id = ? FOR UPDATE',
            [$orderId],
        )->fetch_assoc();

        return $row['status'] ?? null;
    }
}
