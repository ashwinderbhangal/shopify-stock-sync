CREATE TABLE products (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    sku        VARCHAR(64)  NOT NULL,
    name       VARCHAR(255) NOT NULL,
    on_hand    INT          NOT NULL DEFAULT 0,  -- signed: below zero means we sold more than we had
    updated_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_products_sku (sku)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Everything Shopify sends lands here first. Shopify may deliver the same webhook more than once.
CREATE TABLE webhook_events (
    id           BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT PRIMARY KEY,
    webhook_id   VARCHAR(64)      NOT NULL,
    topic        VARCHAR(64)      NOT NULL,
    payload      LONGTEXT         NOT NULL,
    status       ENUM('pending', 'done', 'failed') NOT NULL DEFAULT 'pending',
    attempts     TINYINT UNSIGNED NOT NULL DEFAULT 0,
    last_error   VARCHAR(500)     NULL,
    available_at DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,  -- a retry waits until this time
    received_at  DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    processed_at DATETIME         NULL,
    UNIQUE KEY uq_webhook_events_webhook_id (webhook_id),
    KEY ix_webhook_events_queue (status, available_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE shop_orders (
    shopify_order_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    status           ENUM('open', 'cancelled') NOT NULL,
    review_note      VARCHAR(500)    NULL,  -- set when a person should look at this order
    created_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- One row for every stock change, so any number in products.on_hand can be explained.
CREATE TABLE stock_movements (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    product_id       INT UNSIGNED    NOT NULL,
    shopify_order_id BIGINT UNSIGNED NOT NULL,
    line_item_id     BIGINT UNSIGNED NOT NULL,
    reason           ENUM('sale', 'cancel') NOT NULL,
    quantity         INT             NOT NULL,  -- negative for a sale, positive for a cancel
    created_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_stock_movements_once (shopify_order_id, line_item_id, reason),
    CONSTRAINT fk_stock_movements_product FOREIGN KEY (product_id) REFERENCES products (id),
    CONSTRAINT fk_stock_movements_order FOREIGN KEY (shopify_order_id) REFERENCES shop_orders (shopify_order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
