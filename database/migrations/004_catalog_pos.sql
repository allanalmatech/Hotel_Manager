ALTER TABLE users ADD COLUMN help_enabled TINYINT NOT NULL DEFAULT 1;

CREATE TABLE document_sequences (
    property_id INT UNSIGNED NOT NULL,
    name VARCHAR(20) NOT NULL,
    counter INT UNSIGNED NOT NULL,
    PRIMARY KEY (property_id, name),
    FOREIGN KEY (property_id) REFERENCES properties(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE catalog_categories (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    name VARCHAR(60) NOT NULL,
    icon VARCHAR(20) NOT NULL,
    active TINYINT NOT NULL DEFAULT 1,
    UNIQUE (property_id, id),
    UNIQUE (property_id, name),
    FOREIGN KEY (property_id) REFERENCES properties(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Money is stored as whole minor units of the property currency.
CREATE TABLE catalog_items (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    category_id INT UNSIGNED NOT NULL,
    kind VARCHAR(10) NOT NULL,
    name VARCHAR(80) NOT NULL,
    sku VARCHAR(40) NULL,
    unit VARCHAR(20) NOT NULL,
    price BIGINT UNSIGNED NOT NULL,
    cost BIGINT UNSIGNED NULL,
    track_stock TINYINT NOT NULL DEFAULT 0,
    favorite TINYINT NOT NULL DEFAULT 0,
    active TINYINT NOT NULL DEFAULT 1,
    image_version INT UNSIGNED NOT NULL DEFAULT 0,
    approval VARCHAR(10) NOT NULL DEFAULT 'approved',
    created_by INT UNSIGNED NOT NULL,
    decided_by INT UNSIGNED NULL,
    UNIQUE (property_id, id),
    UNIQUE (property_id, name),
    UNIQUE (property_id, sku),
    CONSTRAINT catalog_items_price CHECK (price > 0),
    CONSTRAINT catalog_items_approval CHECK (approval IN ('pending', 'approved', 'rejected')),
    CONSTRAINT catalog_items_kind CHECK (kind IN ('product', 'service')),
    CONSTRAINT catalog_items_stock CHECK (kind = 'product' OR track_stock = 0),
    FOREIGN KEY (property_id, category_id) REFERENCES catalog_categories(property_id, id),
    FOREIGN KEY (created_by) REFERENCES users(id),
    FOREIGN KEY (decided_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pictures live in the database so that no web-writable folder is needed and backups stay complete.
CREATE TABLE catalog_images (
    item_id INT UNSIGNED PRIMARY KEY,
    jpeg MEDIUMBLOB NOT NULL,
    FOREIGN KEY (item_id) REFERENCES catalog_items(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE catalog_prices (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    item_id INT UNSIGNED NOT NULL,
    price BIGINT UNSIGNED NOT NULL,
    actor_id INT UNSIGNED NOT NULL,
    effective_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    FOREIGN KEY (item_id) REFERENCES catalog_items(id),
    FOREIGN KEY (actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- An item without rows here is sold at every outlet.
CREATE TABLE catalog_item_outlets (
    property_id INT UNSIGNED NOT NULL,
    item_id INT UNSIGNED NOT NULL,
    outlet_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (item_id, outlet_id),
    FOREIGN KEY (property_id, item_id) REFERENCES catalog_items(property_id, id),
    FOREIGN KEY (property_id, outlet_id) REFERENCES outlets(property_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE till_shifts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    outlet_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    open_user_id INT UNSIGNED NULL UNIQUE,
    opening_float BIGINT UNSIGNED NOT NULL,
    opened_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    closed_at DATETIME(6) NULL,
    expected_cash BIGINT NULL,
    counted_cash BIGINT NULL,
    note VARCHAR(200) NOT NULL DEFAULT '',
    UNIQUE (property_id, id),
    FOREIGN KEY (property_id, outlet_id) REFERENCES outlets(property_id, id),
    FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE orders (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    outlet_id INT UNSIGNED NOT NULL,
    number INT UNSIGNED NOT NULL,
    request_key CHAR(32) NOT NULL,
    request_hash CHAR(64) NOT NULL,
    destination VARCHAR(60) NOT NULL DEFAULT '',
    status VARCHAR(12) NOT NULL DEFAULT 'submitted',
    currency CHAR(3) NOT NULL,
    total BIGINT UNSIGNED NOT NULL,
    cancelled_total BIGINT UNSIGNED NOT NULL DEFAULT 0,
    paid BIGINT UNSIGNED NOT NULL DEFAULT 0,
    refunded BIGINT UNSIGNED NOT NULL DEFAULT 0,
    business_date DATE NOT NULL,
    created_by INT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE (property_id, id),
    UNIQUE (property_id, number),
    UNIQUE (property_id, request_key),
    INDEX (property_id, outlet_id, business_date),
    CONSTRAINT orders_status CHECK (status IN ('submitted', 'cancelled')),
    CONSTRAINT orders_cancelled_total CHECK (cancelled_total <= total),
    CONSTRAINT orders_refunded CHECK (refunded <= paid),
    FOREIGN KEY (property_id, outlet_id) REFERENCES outlets(property_id, id),
    FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_lines (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id INT UNSIGNED NOT NULL,
    item_id INT UNSIGNED NOT NULL,
    name VARCHAR(80) NOT NULL,
    sku VARCHAR(40) NULL,
    kind VARCHAR(10) NOT NULL,
    unit VARCHAR(20) NOT NULL,
    track_stock TINYINT NOT NULL,
    unit_price BIGINT UNSIGNED NOT NULL,
    unit_cost BIGINT UNSIGNED NULL,
    quantity INT UNSIGNED NOT NULL,
    cancelled_quantity INT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE (order_id, item_id),
    CONSTRAINT order_lines_cancelled CHECK (cancelled_quantity <= quantity),
    FOREIGN KEY (order_id) REFERENCES orders(id),
    FOREIGN KEY (item_id) REFERENCES catalog_items(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stock_balances (
    property_id INT UNSIGNED NOT NULL,
    outlet_id INT UNSIGNED NOT NULL,
    item_id INT UNSIGNED NOT NULL,
    quantity INT NOT NULL,
    PRIMARY KEY (outlet_id, item_id),
    CONSTRAINT stock_not_negative CHECK (quantity >= 0),
    FOREIGN KEY (property_id, outlet_id) REFERENCES outlets(property_id, id),
    FOREIGN KEY (property_id, item_id) REFERENCES catalog_items(property_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE stock_movements (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    outlet_id INT UNSIGNED NOT NULL,
    item_id INT UNSIGNED NOT NULL,
    reason VARCHAR(12) NOT NULL,
    delta INT NOT NULL,
    balance_after INT NOT NULL,
    order_id INT UNSIGNED NULL,
    note VARCHAR(200) NOT NULL DEFAULT '',
    actor_id INT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    INDEX (outlet_id, item_id, id),
    FOREIGN KEY (property_id, outlet_id) REFERENCES outlets(property_id, id),
    FOREIGN KEY (property_id, item_id) REFERENCES catalog_items(property_id, id),
    FOREIGN KEY (order_id) REFERENCES orders(id),
    FOREIGN KEY (actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stock_requests (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    outlet_id INT UNSIGNED NOT NULL,
    item_id INT UNSIGNED NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    reason VARCHAR(200) NOT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'pending',
    requested_by INT UNSIGNED NOT NULL,
    requested_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    decided_by INT UNSIGNED NULL,
    decided_at DATETIME(6) NULL,
    INDEX (property_id, status),
    CONSTRAINT stock_requests_status CHECK (quantity > 0 AND status IN ('pending', 'approved', 'rejected')),
    FOREIGN KEY (property_id, outlet_id) REFERENCES outlets(property_id, id),
    FOREIGN KEY (property_id, item_id) REFERENCES catalog_items(property_id, id),
    FOREIGN KEY (requested_by) REFERENCES users(id),
    FOREIGN KEY (decided_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    order_id INT UNSIGNED NOT NULL,
    shift_id INT UNSIGNED NOT NULL,
    request_key CHAR(32) NOT NULL,
    method VARCHAR(20) NOT NULL,
    amount BIGINT UNSIGNED NOT NULL,
    tendered BIGINT UNSIGNED NOT NULL,
    reference VARCHAR(60) NOT NULL DEFAULT '',
    actor_id INT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE (property_id, request_key),
    CONSTRAINT payments_amount CHECK (amount > 0 AND tendered >= amount),
    FOREIGN KEY (property_id, order_id) REFERENCES orders(property_id, id),
    FOREIGN KEY (property_id, shift_id) REFERENCES till_shifts(property_id, id),
    FOREIGN KEY (actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The snapshot never changes after issue. Only the print counter does.
CREATE TABLE receipts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    number INT UNSIGNED NOT NULL,
    order_id INT UNSIGNED NOT NULL,
    payment_id INT UNSIGNED NOT NULL UNIQUE,
    snapshot JSON NOT NULL,
    prints INT UNSIGNED NOT NULL DEFAULT 0,
    issued_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE (property_id, number),
    FOREIGN KEY (property_id, order_id) REFERENCES orders(property_id, id),
    FOREIGN KEY (payment_id) REFERENCES payments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cancellation_requests (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    order_id INT UNSIGNED NOT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'pending',
    reason VARCHAR(200) NOT NULL,
    requested_by INT UNSIGNED NOT NULL,
    requested_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    decided_by INT UNSIGNED NULL,
    decided_at DATETIME(6) NULL,
    decision_note VARCHAR(200) NOT NULL DEFAULT '',
    INDEX (property_id, status),
    CONSTRAINT cancellation_status CHECK (status IN ('pending', 'approved', 'rejected')),
    FOREIGN KEY (property_id, order_id) REFERENCES orders(property_id, id),
    FOREIGN KEY (requested_by) REFERENCES users(id),
    FOREIGN KEY (decided_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cancellation_lines (
    request_id INT UNSIGNED NOT NULL,
    order_line_id INT UNSIGNED NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    returned_quantity INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (request_id, order_line_id),
    CONSTRAINT cancellation_returned CHECK (quantity > 0 AND returned_quantity <= quantity),
    FOREIGN KEY (request_id) REFERENCES cancellation_requests(id),
    FOREIGN KEY (order_line_id) REFERENCES order_lines(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE refunds (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    order_id INT UNSIGNED NOT NULL,
    shift_id INT UNSIGNED NULL,
    request_key CHAR(32) NOT NULL,
    method VARCHAR(20) NOT NULL,
    amount BIGINT UNSIGNED NOT NULL,
    reference VARCHAR(60) NOT NULL DEFAULT '',
    actor_id INT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE (property_id, request_key),
    CONSTRAINT refunds_amount CHECK (amount > 0),
    FOREIGN KEY (property_id, order_id) REFERENCES orders(property_id, id),
    FOREIGN KEY (property_id, shift_id) REFERENCES till_shifts(property_id, id),
    FOREIGN KEY (actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Existing installations gain the new grants here. Fresh installations are seeded by the web installer.
INSERT INTO permissions (code)
SELECT p.code FROM (
    SELECT 'catalog.manage' AS code UNION ALL SELECT 'stock.adjust' UNION ALL SELECT 'orders.create'
    UNION ALL SELECT 'payments.collect' UNION ALL SELECT 'orders.cancel.request' UNION ALL SELECT 'orders.cancel.approve'
    UNION ALL SELECT 'refunds.execute' UNION ALL SELECT 'tills.review'
    UNION ALL SELECT 'catalog.propose' UNION ALL SELECT 'stock.request' UNION ALL SELECT 'reports.view'
) p JOIN installation i ON i.id = 1 AND i.installed_at IS NOT NULL;

INSERT INTO role_permissions (role_id, permission_code)
SELECT r.id, p.code FROM roles r JOIN permissions p
    ON p.code IN ('catalog.manage', 'stock.adjust', 'orders.create', 'payments.collect', 'orders.cancel.request', 'orders.cancel.approve', 'refunds.execute', 'tills.review', 'catalog.propose', 'stock.request', 'reports.view')
WHERE (r.name = 'Super Admin' AND r.protected_role = 1)
    OR (r.protected_role = 0 AND (
        (r.name = 'Admin' AND p.code IN ('catalog.manage', 'stock.adjust', 'orders.create', 'orders.cancel.request', 'orders.cancel.approve', 'tills.review', 'reports.view'))
        OR (r.name = 'Manager' AND p.code IN ('reports.view', 'catalog.propose', 'stock.adjust', 'orders.create', 'payments.collect', 'orders.cancel.request', 'orders.cancel.approve', 'refunds.execute', 'tills.review'))
        OR (r.name = 'Waiter' AND p.code IN ('orders.create', 'orders.cancel.request'))
        OR (r.name = 'Supervisor' AND p.code IN ('orders.create', 'orders.cancel.request', 'catalog.propose', 'stock.request'))
        OR (r.name IN ('Receptionist', 'Cashier') AND p.code IN ('orders.create', 'payments.collect', 'orders.cancel.request', 'catalog.propose', 'stock.request'))
        OR (r.name = 'Finance' AND p.code IN ('reports.view', 'refunds.execute', 'tills.review'))
        OR (r.name = 'Storekeeper' AND p.code IN ('stock.adjust', 'catalog.propose'))
    ));
