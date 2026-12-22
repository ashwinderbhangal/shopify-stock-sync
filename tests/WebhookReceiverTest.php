<?php

declare(strict_types=1);

namespace StockSync\Tests;

use StockSync\WebhookReceiver;

final class WebhookReceiverTest extends DatabaseTestCase
{
    public function testSavesASignedWebhookWithoutChangingStock(): void
    {
        self::assertSame(200, $this->send('orders/create', 'w1', $this->order(1, ['SW-24', 2])));

        self::assertSame('pending', $this->value('SELECT status FROM webhook_events'));
        self::assertSame(10, $this->onHand('SW-24'));
    }

    public function testDoesNotStoreCustomerDetails(): void
    {
        $this->send('orders/create', 'w1', $this->order(1, ['SW-24', 2]));

        self::assertStringNotContainsString('buyer@example.com', $this->value('SELECT payload FROM webhook_events'));
    }

    public function testSavesARepeatedWebhookOnce(): void
    {
        $this->send('orders/create', 'w1', $this->order(1, ['SW-24', 2]));

        self::assertSame(200, $this->send('orders/create', 'w1', $this->order(1, ['SW-24', 2])));
        self::assertEquals(1, $this->value('SELECT COUNT(*) FROM webhook_events'));
    }

    public function testRefusesABadSignature(): void
    {
        self::assertSame(401, $this->send('orders/create', 'w1', $this->order(1), ['x-shopify-hmac-sha256' => 'wrong']));
        self::assertEquals(0, $this->value('SELECT COUNT(*) FROM webhook_events'));
    }

    public function testRefusesEverythingWhenTheSecretIsEmpty(): void
    {
        $body = '{"id":1}';
        $receiver = new WebhookReceiver($this->db, '', self::SHOP);

        self::assertSame(401, $receiver->receive($body, [
            'x-shopify-hmac-sha256' => base64_encode(hash_hmac('sha256', $body, '', true)),
        ]));
    }

    public function testRefusesAnotherShop(): void
    {
        self::assertSame(400, $this->send('orders/create', 'w1', $this->order(1), ['x-shopify-shop-domain' => 'other.myshopify.com']));
    }

    public function testRefusesABodyThatIsNotAnOrder(): void
    {
        self::assertSame(400, $this->send('orders/create', 'w1', ['hello' => 'world']));
    }

    public function testAcceptsButIgnoresOtherTopics(): void
    {
        self::assertSame(200, $this->send('products/update', 'w1', $this->order(1)));
        self::assertEquals(0, $this->value('SELECT COUNT(*) FROM webhook_events'));
    }
}
