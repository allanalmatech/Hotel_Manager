-- A room type is sold as a service of the catalog, so its price, its sales and its cancellations work like any other.
CREATE TABLE room_types (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    outlet_id INT UNSIGNED NOT NULL,
    item_id INT UNSIGNED NOT NULL UNIQUE,
    sleeps TINYINT UNSIGNED NOT NULL,
    UNIQUE (property_id, id),
    FOREIGN KEY (property_id, outlet_id) REFERENCES outlets(property_id, id),
    FOREIGN KEY (property_id, item_id) REFERENCES catalog_items(property_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE rooms (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    type_id INT UNSIGNED NOT NULL,
    number VARCHAR(20) NOT NULL,
    floor VARCHAR(40) NOT NULL DEFAULT '',
    clean TINYINT NOT NULL DEFAULT 1,
    created_on DATE NOT NULL,
    retired_on DATE NULL,
    UNIQUE (property_id, id),
    UNIQUE (property_id, number),
    FOREIGN KEY (property_id, type_id) REFERENCES room_types(property_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One booking is one room with its own bill. Bookings made together share a request key.
CREATE TABLE bookings (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    outlet_id INT UNSIGNED NOT NULL,
    number INT UNSIGNED NOT NULL,
    request_key CHAR(32) NOT NULL,
    room_id INT UNSIGNED NOT NULL,
    first_room_id INT UNSIGNED NOT NULL,
    status VARCHAR(10) NOT NULL,
    guest VARCHAR(100) NOT NULL,
    phone VARCHAR(30) NOT NULL DEFAULT '',
    id_kind VARCHAR(30) NOT NULL DEFAULT '',
    id_number VARCHAR(60) NOT NULL DEFAULT '',
    adults TINYINT UNSIGNED NOT NULL,
    children TINYINT UNSIGNED NOT NULL DEFAULT 0,
    arrive DATE NOT NULL,
    `leave` DATE NOT NULL,
    rate BIGINT UNSIGNED NOT NULL,
    hold_until DATETIME NULL,
    allow_charges TINYINT NOT NULL DEFAULT 1,
    note VARCHAR(200) NOT NULL DEFAULT '',
    paid BIGINT UNSIGNED NOT NULL DEFAULT 0,
    refunded BIGINT UNSIGNED NOT NULL DEFAULT 0,
    kept BIGINT UNSIGNED NOT NULL DEFAULT 0,
    created_by INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    checked_in_by INT UNSIGNED NULL,
    checked_in_at DATETIME NULL,
    checked_out_by INT UNSIGNED NULL,
    checked_out_at DATETIME NULL,
    end_note VARCHAR(200) NOT NULL DEFAULT '',
    UNIQUE (property_id, id),
    UNIQUE (property_id, number),
    UNIQUE (property_id, request_key, first_room_id),
    KEY (property_id, status),
    CONSTRAINT bookings_status CHECK (status IN ('held', 'booked', 'in', 'out', 'cancelled')),
    CONSTRAINT bookings_dates CHECK (`leave` > arrive),
    CONSTRAINT bookings_money CHECK (refunded + kept <= paid),
    FOREIGN KEY (property_id, outlet_id) REFERENCES outlets(property_id, id),
    FOREIGN KEY (property_id, room_id) REFERENCES rooms(property_id, id),
    FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE room_closures (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    room_id INT UNSIGNED NOT NULL,
    reason VARCHAR(100) NOT NULL,
    created_by INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (room_id) REFERENCES rooms(id),
    FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE orders ADD COLUMN booking_id INT UNSIGNED NULL, ADD FOREIGN KEY (property_id, booking_id) REFERENCES bookings(property_id, id);

-- The key makes it impossible to give one room to two people, or to a guest and a repair, on the same night.
CREATE TABLE room_nights (
    room_id INT UNSIGNED NOT NULL,
    night DATE NOT NULL,
    booking_id INT UNSIGNED NULL,
    closure_id INT UNSIGNED NULL,
    order_id INT UNSIGNED NULL UNIQUE,
    PRIMARY KEY (room_id, night),
    KEY (night),
    CONSTRAINT room_nights_use CHECK ((booking_id IS NULL) <> (closure_id IS NULL)),
    FOREIGN KEY (room_id) REFERENCES rooms(id),
    FOREIGN KEY (booking_id) REFERENCES bookings(id),
    FOREIGN KEY (closure_id) REFERENCES room_closures(id),
    FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Money is received for one order or for one room bill.
ALTER TABLE payments MODIFY order_id INT UNSIGNED NULL, ADD COLUMN booking_id INT UNSIGNED NULL, ADD FOREIGN KEY (property_id, booking_id) REFERENCES bookings(property_id, id),
    ADD CONSTRAINT payments_for CHECK ((order_id IS NULL) <> (booking_id IS NULL));
ALTER TABLE receipts MODIFY order_id INT UNSIGNED NULL, ADD COLUMN booking_id INT UNSIGNED NULL, ADD FOREIGN KEY (property_id, booking_id) REFERENCES bookings(property_id, id),
    ADD CONSTRAINT receipts_for CHECK ((order_id IS NULL) <> (booking_id IS NULL));
ALTER TABLE refunds MODIFY order_id INT UNSIGNED NULL, ADD COLUMN booking_id INT UNSIGNED NULL, ADD FOREIGN KEY (property_id, booking_id) REFERENCES bookings(property_id, id),
    ADD CONSTRAINT refunds_for CHECK ((order_id IS NULL) <> (booking_id IS NULL));

INSERT INTO accounts (property_id, code, name, kind, category) SELECT id, '2200', 'Deposits from guests', 'liability', 0 FROM properties;

INSERT INTO permissions (code)
SELECT p.code FROM (SELECT 'bookings.manage' AS code UNION ALL SELECT 'rooms.clean' UNION ALL SELECT 'rooms.manage') p JOIN installation i ON i.id = 1 AND i.installed_at IS NOT NULL;

INSERT INTO role_permissions (role_id, permission_code)
SELECT r.id, p.code FROM roles r JOIN permissions p ON p.code IN ('bookings.manage', 'rooms.clean', 'rooms.manage')
WHERE (r.name = 'Super Admin' AND r.protected_role = 1)
    OR (r.protected_role = 0 AND (
        r.name = 'Admin'
        OR (r.name IN ('Manager', 'Receptionist') AND p.code IN ('bookings.manage', 'rooms.clean'))
        OR (r.name IN ('Supervisor', 'Housekeeping') AND p.code = 'rooms.clean')
    ));
