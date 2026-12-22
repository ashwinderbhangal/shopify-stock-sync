<?php

declare(strict_types=1);

namespace StockSync\Tests;

use StockSync\Worker;

final class WorkerTest extends DatabaseTestCase
{
    public function testAnOrderTakesStockAndRecordsWhy(): void
    {
        $this->send('orders/create', 'w1', $this->order(1, ['SW-24', 2], ['AP-1', 1]));

        self::assertSame(['done' => 1, 'errors' => 0], $this->work());
        self::assertSame(8, $this->onHand('SW-24'));
        self::assertSame(4, $this->onHand('AP-1'));
        self::assertEquals(-3, $this->value('SELECT SUM(quantity) FROM stock_movements'));
    }

    public function testTheSameOrderUnderTwoWebhookIdsCountsOnce(): void
    {
        $this->send('orders/create', 'w1', $this->order(1, ['SW-24', 2]));
        $this->send('orders/create', 'w2', $this->order(1, ['SW-24', 2]));

        self::assertSame(['done' => 2, 'errors' => 0], $this->work());
        self::assertSame(8, $this->onHand('SW-24'));
    }

    public function testCancellingGivesTheStockBackOnce(): void
    {
        $this->send('orders/create', 'w1', $this->order(1, ['SW-24', 2]));
        $this->send('orders/cancelled', 'w2', $this->order(1, ['SW-24', 2]));
        $this->send('orders/cancelled', 'w3', $this->order(1, ['SW-24', 2]));

        $this->work();

        self::assertSame(10, $this->onHand('SW-24'));
        self::assertSame('cancelled', $this->value('SELECT status FROM shop_orders'));
    }

    public function testACancellationThatArrivesFirstStopsTheLateOrder(): void
    {
        $this->send('orders/cancelled', 'w1', $this->order(1, ['SW-24', 2]));
        $this->send('orders/create', 'w2', $this->order(1, ['SW-24', 2]));

        $this->work();

        self::assertSame(10, $this->onHand('SW-24'));
    }

    public function testAnUnknownSkuIsNotedAndTheOtherLinesStillCount(): void
    {
        $this->send('orders/create', 'w1', $this->order(1, ['GONE', 1], ['SW-24', 2], ['', 1]));

        $this->work();

        self::assertSame(8, $this->onHand('SW-24'));
        self::assertSame('unknown SKU GONE; line 102 has no SKU', $this->value('SELECT review_note FROM shop_orders'));
    }

    public function testCancellingGivesNothingBackForALineThatTookNothing(): void
    {
        $this->send('orders/create', 'w1', $this->order(1, ['GONE', 3], ['SW-24', 2]));
        $this->send('orders/cancelled', 'w2', $this->order(1, ['GONE', 3], ['SW-24', 2]));

        $this->work();

        self::assertSame(10, $this->onHand('SW-24'));
        self::assertEquals(0, $this->value('SELECT SUM(quantity) FROM stock_movements'));
    }

    public function testSellingMoreThanWeHaveIsRecordedAndNoted(): void
    {
        $this->send('orders/create', 'w1', $this->order(1, ['AP-1', 7]));

        $this->work();

        self::assertSame(-2, $this->onHand('AP-1'));
        self::assertSame('oversold AP-1, stock is now -2', $this->value('SELECT review_note FROM shop_orders'));
    }

    public function testABadLineUndoesTheWholeOrderAndTheNextOrderStillRuns(): void
    {
        $this->send('orders/create', 'w1', $this->order(1, ['SW-24', 2], ['AP-1', 0]));
        $this->send('orders/create', 'w2', $this->order(2, ['AP-1', 1]));

        self::assertSame(['done' => 1, 'errors' => 1], $this->work());
        self::assertSame(10, $this->onHand('SW-24'), 'the first line of the bad order was undone');
        self::assertSame(4, $this->onHand('AP-1'));
        self::assertEquals(0, $this->value('SELECT COUNT(*) FROM shop_orders WHERE shopify_order_id = 1'));
    }

    public function testAFailedEventWaitsThenGivesUpAfterTheLastAttempt(): void
    {
        $this->send('orders/create', 'w1', $this->order(1, ['AP-1', 0]));

        $this->work();
        self::assertSame(['done' => 0, 'errors' => 0], $this->work(), 'it is not tried again straight away');

        for ($i = 1; $i < Worker::MAX_ATTEMPTS; $i++) {
            $this->db->query('UPDATE webhook_events SET available_at = NOW()');
            $this->work();
        }

        self::assertSame('failed', $this->value('SELECT status FROM webhook_events'));
        self::assertEquals(Worker::MAX_ATTEMPTS, $this->value('SELECT attempts FROM webhook_events'));
        self::assertStringContainsString('without a valid id or quantity', $this->value('SELECT last_error FROM webhook_events'));
    }
}
