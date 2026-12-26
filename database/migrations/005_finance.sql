ALTER TABLE properties ADD COLUMN expense_limit BIGINT UNSIGNED NOT NULL DEFAULT 0, ADD COLUMN books_closed_to DATE NULL;

-- Spending categories are accounts too, marked with category = 1.
CREATE TABLE accounts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    code VARCHAR(10) NOT NULL,
    name VARCHAR(80) NOT NULL,
    kind VARCHAR(10) NOT NULL,
    category TINYINT NOT NULL DEFAULT 0,
    active TINYINT NOT NULL DEFAULT 1,
    budget BIGINT UNSIGNED NULL,
    UNIQUE (property_id, id),
    UNIQUE (property_id, code),
    UNIQUE (property_id, name),
    CONSTRAINT accounts_kind CHECK (kind IN ('asset', 'liability', 'equity', 'income', 'expense')),
    FOREIGN KEY (property_id) REFERENCES properties(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Entries are never changed or deleted. A mistake is corrected by a second entry.
CREATE TABLE journal_entries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    entry_date DATE NOT NULL,
    source VARCHAR(20) NOT NULL,
    source_id BIGINT UNSIGNED NOT NULL,
    document VARCHAR(30) NOT NULL,
    detail VARCHAR(200) NOT NULL,
    actor_id INT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE (property_id, source, source_id),
    INDEX (property_id, entry_date),
    FOREIGN KEY (property_id) REFERENCES properties(id),
    FOREIGN KEY (actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Debits are positive and credits negative, so the lines of one entry always add up to zero.
CREATE TABLE journal_lines (
    entry_id BIGINT UNSIGNED NOT NULL,
    line_no TINYINT UNSIGNED NOT NULL,
    account_id INT UNSIGNED NOT NULL,
    department_id INT UNSIGNED NULL,
    amount BIGINT NOT NULL,
    PRIMARY KEY (entry_id, line_no),
    INDEX (account_id, entry_id),
    CONSTRAINT journal_lines_amount CHECK (amount <> 0),
    FOREIGN KEY (entry_id) REFERENCES journal_entries(id),
    FOREIGN KEY (account_id) REFERENCES accounts(id),
    FOREIGN KEY (department_id) REFERENCES departments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE expenses (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    number INT UNSIGNED NOT NULL,
    request_key CHAR(32) NOT NULL,
    account_id INT UNSIGNED NOT NULL,
    department_id INT UNSIGNED NULL,
    detail VARCHAR(120) NOT NULL,
    supplier VARCHAR(80) NOT NULL DEFAULT '',
    document VARCHAR(40) NOT NULL DEFAULT '',
    amount BIGINT UNSIGNED NOT NULL,
    expense_date DATE NOT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'asked',
    created_by INT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    decided_by INT UNSIGNED NULL,
    decided_at DATETIME(6) NULL,
    decision_note VARCHAR(200) NOT NULL DEFAULT '',
    method VARCHAR(20) NULL,
    shift_id INT UNSIGNED NULL,
    reference VARCHAR(60) NOT NULL DEFAULT '',
    paid_by INT UNSIGNED NULL,
    paid_at DATETIME(6) NULL,
    corrected_by INT UNSIGNED NULL,
    corrected_at DATETIME(6) NULL,
    correction_note VARCHAR(200) NOT NULL DEFAULT '',
    checked_by INT UNSIGNED NULL,
    check_note VARCHAR(200) NOT NULL DEFAULT '',
    UNIQUE (property_id, id),
    UNIQUE (property_id, number),
    UNIQUE (property_id, request_key),
    INDEX (property_id, expense_date),
    INDEX (property_id, account_id, expense_date),
    CONSTRAINT expenses_amount CHECK (amount > 0),
    CONSTRAINT expenses_status CHECK (status IN ('asked', 'approved', 'refused', 'paid', 'corrected')),
    CONSTRAINT expenses_paid CHECK (status <> 'paid' OR (method IS NOT NULL AND paid_by IS NOT NULL)),
    FOREIGN KEY (property_id, account_id) REFERENCES accounts(property_id, id),
    FOREIGN KEY (department_id) REFERENCES departments(id),
    FOREIGN KEY (property_id, shift_id) REFERENCES till_shifts(property_id, id),
    FOREIGN KEY (created_by) REFERENCES users(id),
    FOREIGN KEY (decided_by) REFERENCES users(id),
    FOREIGN KEY (paid_by) REFERENCES users(id),
    FOREIGN KEY (corrected_by) REFERENCES users(id),
    FOREIGN KEY (checked_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE expense_files (
    expense_id INT UNSIGNED PRIMARY KEY,
    mime VARCHAR(20) NOT NULL,
    data MEDIUMBLOB NOT NULL,
    FOREIGN KEY (expense_id) REFERENCES expenses(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Banking and other moves between the hotel's own money. Never income or an expense.
CREATE TABLE money_moves (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    number INT UNSIGNED NOT NULL,
    request_key CHAR(32) NOT NULL,
    from_account INT UNSIGNED NOT NULL,
    to_account INT UNSIGNED NOT NULL,
    amount BIGINT UNSIGNED NOT NULL,
    move_date DATE NOT NULL,
    reference VARCHAR(60) NOT NULL DEFAULT '',
    note VARCHAR(200) NOT NULL DEFAULT '',
    status VARCHAR(10) NOT NULL DEFAULT 'asked',
    created_by INT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    decided_by INT UNSIGNED NULL,
    decided_at DATETIME(6) NULL,
    decision_note VARCHAR(200) NOT NULL DEFAULT '',
    UNIQUE (property_id, number),
    UNIQUE (property_id, request_key),
    INDEX (property_id, status),
    CONSTRAINT money_moves_amount CHECK (amount > 0 AND from_account <> to_account),
    CONSTRAINT money_moves_status CHECK (status IN ('asked', 'done', 'refused', 'corrected')),
    FOREIGN KEY (property_id, from_account) REFERENCES accounts(property_id, id),
    FOREIGN KEY (property_id, to_account) REFERENCES accounts(property_id, id),
    FOREIGN KEY (created_by) REFERENCES users(id),
    FOREIGN KEY (decided_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Everything below is for hotels that are already installed. Fresh installations are seeded by the web installer.
INSERT INTO accounts (property_id, code, name, kind, category)
SELECT p.id, a.code, a.name, a.kind, a.category FROM properties p JOIN (
    SELECT '1000' AS code, 'Cash' AS name, 'asset' AS kind, 0 AS category
    UNION ALL SELECT '1010', 'Mobile money', 'asset', 0
    UNION ALL SELECT '1020', 'Card payments', 'asset', 0
    UNION ALL SELECT '1030', 'Bank', 'asset', 0
    UNION ALL SELECT '1100', 'Owed by guests', 'asset', 0
    UNION ALL SELECT '1200', 'Stock on the shelf', 'asset', 0
    UNION ALL SELECT '2000', 'Owed to suppliers', 'liability', 0
    UNION ALL SELECT '2100', 'Stock bought for selling', 'liability', 1
    UNION ALL SELECT '3000', 'Owner and opening balances', 'equity', 0
    UNION ALL SELECT '4000', 'Sales', 'income', 0
    UNION ALL SELECT '5000', 'Cost of goods sold', 'expense', 0
    UNION ALL SELECT '5100', 'Stock lost, wasted or revalued', 'expense', 0
    UNION ALL SELECT '5200', 'Till differences', 'expense', 0
    UNION ALL SELECT '6010', 'Power, water and internet', 'expense', 1
    UNION ALL SELECT '6020', 'Cleaning supplies', 'expense', 1
    UNION ALL SELECT '6030', 'Wages and staff allowances', 'expense', 1
    UNION ALL SELECT '6040', 'Repairs and maintenance', 'expense', 1
    UNION ALL SELECT '6050', 'Food and kitchen supplies', 'expense', 1
    UNION ALL SELECT '6060', 'Transport and fuel', 'expense', 1
    UNION ALL SELECT '6070', 'Rent', 'expense', 1
    UNION ALL SELECT '6080', 'Licences and taxes', 'expense', 1
    UNION ALL SELECT '6090', 'Bank and mobile money charges', 'expense', 1
    UNION ALL SELECT '6100', 'Advertising', 'expense', 1
    UNION ALL SELECT '6900', 'Other expenses', 'expense', 1
) a;

-- Sales made before the books existed come in as one opening entry, dated today, against the owner account.
CREATE TABLE opening_amounts (property_id INT UNSIGNED NOT NULL, code VARCHAR(10) NOT NULL, amount BIGINT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO opening_amounts
SELECT property_id, CASE method WHEN 'cash' THEN '1000' WHEN 'mobile_money' THEN '1010' WHEN 'card' THEN '1020' ELSE '1030' END, CAST(amount AS SIGNED) FROM payments
UNION ALL SELECT property_id, CASE method WHEN 'cash' THEN '1000' WHEN 'mobile_money' THEN '1010' WHEN 'card' THEN '1020' ELSE '1030' END, -CAST(amount AS SIGNED) FROM refunds
UNION ALL SELECT property_id, '1000', counted_cash - expected_cash FROM till_shifts WHERE closed_at IS NOT NULL
UNION ALL SELECT property_id, '1100', CAST(total AS SIGNED) - CAST(cancelled_total AS SIGNED) - CAST(paid AS SIGNED) + CAST(refunded AS SIGNED) FROM orders
UNION ALL SELECT b.property_id, '1200', b.quantity * CAST(COALESCE(i.cost, 0) AS SIGNED) FROM stock_balances b JOIN catalog_items i ON i.id = b.item_id;

INSERT INTO opening_amounts SELECT property_id, '3000', -SUM(amount) FROM opening_amounts GROUP BY property_id;

INSERT INTO journal_entries (property_id, entry_date, source, source_id, document, detail, actor_id)
SELECT o.property_id, UTC_DATE(), 'opening', o.property_id, 'Opening', 'Brought in from sales before the books were started', (SELECT MIN(u.id) FROM users u WHERE u.property_id = o.property_id)
FROM opening_amounts o GROUP BY o.property_id HAVING SUM(ABS(o.amount)) > 0;

INSERT INTO journal_lines (entry_id, line_no, account_id, amount)
SELECT e.id, ROW_NUMBER() OVER (PARTITION BY e.id ORDER BY a.code), a.id, t.amount
FROM (SELECT property_id, code, SUM(amount) AS amount FROM opening_amounts GROUP BY property_id, code HAVING SUM(amount) <> 0) t
JOIN journal_entries e ON e.property_id = t.property_id AND e.source = 'opening'
JOIN accounts a ON a.property_id = t.property_id AND a.code = t.code;

DROP TABLE opening_amounts;

INSERT INTO permissions (code)
SELECT p.code FROM (
    SELECT 'expenses.record' AS code UNION ALL SELECT 'expenses.approve' UNION ALL SELECT 'money.move'
    UNION ALL SELECT 'ledgers.view' UNION ALL SELECT 'books.close'
) p JOIN installation i ON i.id = 1 AND i.installed_at IS NOT NULL;

INSERT INTO role_permissions (role_id, permission_code)
SELECT r.id, p.code FROM roles r JOIN permissions p ON p.code IN ('expenses.record', 'expenses.approve', 'money.move', 'ledgers.view', 'books.close')
WHERE (r.name = 'Super Admin' AND r.protected_role = 1)
    OR (r.protected_role = 0 AND (
        r.name = 'Finance'
        OR (r.name = 'Admin' AND p.code IN ('expenses.record', 'expenses.approve', 'ledgers.view'))
        OR (r.name = 'Manager' AND p.code IN ('expenses.record', 'expenses.approve'))
        OR (r.name = 'Receptionist' AND p.code IN ('expenses.record', 'money.move'))
        OR (r.name IN ('Supervisor', 'Cashier', 'Storekeeper') AND p.code = 'expenses.record')
    ));
