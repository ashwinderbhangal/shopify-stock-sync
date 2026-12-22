<?php

declare(strict_types=1);

namespace StockSync;

use mysqli;
use Throwable;
use UnexpectedValueException;

/** Works through the saved webhooks, oldest first. */
final class Worker
{
    public const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly mysqli $db,
        private readonly OrderStock $stock,
    ) {
    }

    /** @return array{done: int, errors: int} */
    public function run(int $limit = 200): array
    {
        $result = ['done' => 0, 'errors' => 0];
        while ($result['done'] + $result['errors'] < $limit && ($event = $this->next()) !== null) {
            $result[$this->process($event) ? 'done' : 'errors']++;
        }

        return $result;
    }

    /** @return array<string, mixed>|null */
    private function next(): ?array
    {
        return $this->db->query(
            "SELECT id, webhook_id, topic, payload, attempts FROM webhook_events
             WHERE status = 'pending' AND available_at <= NOW() ORDER BY id LIMIT 1"
        )->fetch_assoc();
    }

    /** @param array<string, mixed> $event */
    private function process(array $event): bool
    {
        try {
            // The stock change and the "done" mark are saved together. A crash in between
            // leaves neither, so the event is simply picked up again.
            Database::transaction($this->db, function () use ($event): void {
                $order = json_decode($event['payload'], true, 512, JSON_THROW_ON_ERROR);
                match ($event['topic']) {
                    'orders/create' => $this->stock->orderCreated($order),
                    'orders/cancelled' => $this->stock->orderCancelled($order['id']),
                    default => throw new UnexpectedValueException("No handler for {$event['topic']}"),
                };
                $this->db->execute_query(
                    "UPDATE webhook_events SET status = 'done', attempts = attempts + 1, last_error = NULL, processed_at = NOW() WHERE id = ?",
                    [$event['id']],
                );
            });

            return true;
        } catch (Throwable $error) {
            $this->recordFailure($event, $error);

            return false;
        }
    }

    /** @param array<string, mixed> $event */
    private function recordFailure(array $event, Throwable $error): void
    {
        $attempt = (int) $event['attempts'] + 1;
        $status = $attempt >= self::MAX_ATTEMPTS ? 'failed' : 'pending';

        // Wait 2, 4, 8, then 16 minutes. One bad order never blocks the ones behind it.
        $this->db->execute_query(
            'UPDATE webhook_events SET status = ?, attempts = ?, last_error = ?, available_at = NOW() + INTERVAL ? MINUTE WHERE id = ?',
            [$status, $attempt, mb_substr($error->getMessage(), 0, 500), 2 ** $attempt, $event['id']],
        );
        Log::write('error', 'Webhook not processed', [
            'webhook_id' => $event['webhook_id'],
            'attempt' => $attempt,
            'status' => $status,
            'error' => $error->getMessage(),
        ]);
    }
}
