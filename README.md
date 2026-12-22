# Shopify stock sync

Keeps a MySQL stock table in step with Shopify orders. Plain PHP 8.2 and mysqli, no framework.

This is a small sample project. All my recent work is private client or company code, so I made this to show how I
work. I used AI tools to build it and reviewed all of it. It has not run in production.

## How it works

1. **Receive.** `public/webhook.php` checks the signature, saves the webhook in `webhook_events` and answers at once.
2. **Process.** `bin/process.php` runs from cron every minute, takes the saved webhooks in order and changes the stock.

New orders take stock. Cancelled orders give it back.

## What it protects against

| Problem | What happens |
|---|---|
| Shopify sends the same webhook twice | A unique key on the webhook id saves it once |
| The same order arrives under two webhook ids | The order is counted once |
| The cancellation arrives before the order | The late order takes no stock |
| The script dies halfway through an order | The transaction undoes all of it, and the next run tries again |
| One order has bad data | It is retried 5 times and then marked `failed`. Other orders carry on |
| A SKU is unknown, or we sold more than we had | The order gets a `review_note` for a person to check |
| Someone sends a fake webhook | It is refused, because the signature is wrong |
| Customer details | Never saved. Only the order id, SKUs and quantities are kept |

Every stock change is one row in `stock_movements`, so any stock number can be explained.

## Set up

You need PHP 8.2+, MySQL 8 and Composer.

```
composer install
cp .env.example .env          # then fill it in
php bin/migrate.php
```

Point the web server at `public/`, add the `orders/create` and `orders/cancelled` webhooks in Shopify, and run the
worker from cron:

```
* * * * * php /path/to/bin/process.php
```

## Tests

The tests use a real database and empty it, so they refuse to run unless its name ends with `_test`.

```
mysql -e "CREATE DATABASE stock_sync_test"
composer test
```

Set `DB_HOST`, `DB_PORT`, `DB_USER` and `DB_PASSWORD` if yours differ from the ones in `phpunit.xml`.

## Not included

- Edited orders, partial refunds and returns.
- Sending our stock numbers back to Shopify.
- A screen for failed webhooks and review notes. For now, look in the tables.
- An alert when something fails. The worker exits with code 1, so cron or a monitor can pick it up.
