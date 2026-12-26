-- A service booked by time, such as a sauna, a massage or a meeting room. Its price and its sales stay in the catalog.
CREATE TABLE service_times (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    outlet_id INT UNSIGNED NOT NULL,
    item_id INT UNSIGNED NOT NULL UNIQUE,
    places SMALLINT UNSIGNED NOT NULL,
    minutes SMALLINT UNSIGNED NOT NULL,
    opens SMALLINT UNSIGNED NOT NULL,
    closes SMALLINT UNSIGNED NOT NULL,
    active TINYINT NOT NULL DEFAULT 1,
    UNIQUE (property_id, id),
    CONSTRAINT service_times_hours CHECK (places > 0 AND minutes > 0 AND closes <= 1440 AND opens + minutes <= closes),
    FOREIGN KEY (property_id, outlet_id) REFERENCES outlets(property_id, id),
    FOREIGN KEY (property_id, item_id) REFERENCES catalog_items(property_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One guest or group at one time. starts and ends are in the hotel's own time, as people say them.
CREATE TABLE visits (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    service_id INT UNSIGNED NOT NULL,
    number INT UNSIGNED NOT NULL,
    request_key CHAR(32) NOT NULL,
    status VARCHAR(10) NOT NULL,
    starts DATETIME NOT NULL,
    ends DATETIME NOT NULL,
    times TINYINT UNSIGNED NOT NULL,
    places SMALLINT UNSIGNED NOT NULL,
    guest VARCHAR(100) NOT NULL,
    phone VARCHAR(30) NOT NULL DEFAULT '',
    note VARCHAR(200) NOT NULL DEFAULT '',
    booking_id INT UNSIGNED NULL,
    order_id INT UNSIGNED NULL UNIQUE,
    tag VARCHAR(20) NOT NULL DEFAULT '',
    kept VARCHAR(200) NOT NULL DEFAULT '',
    end_note VARCHAR(200) NOT NULL DEFAULT '',
    created_by INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    started_by INT UNSIGNED NULL,
    started_at DATETIME NULL,
    finished_by INT UNSIGNED NULL,
    finished_at DATETIME NULL,
    UNIQUE (property_id, number),
    UNIQUE (property_id, request_key),
    KEY (service_id, starts),
    KEY (property_id, status),
    CONSTRAINT visits_status CHECK (status IN ('booked', 'in', 'done', 'cancelled')),
    CONSTRAINT visits_time CHECK (ends > starts AND places > 0),
    FOREIGN KEY (property_id, service_id) REFERENCES service_times(property_id, id),
    FOREIGN KEY (property_id, booking_id) REFERENCES bookings(property_id, id),
    FOREIGN KEY (order_id) REFERENCES orders(id),
    FOREIGN KEY (created_by) REFERENCES users(id),
    FOREIGN KEY (started_by) REFERENCES users(id),
    FOREIGN KEY (finished_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO permissions (code) SELECT 'sessions.manage' FROM installation WHERE id = 1 AND installed_at IS NOT NULL;

INSERT INTO role_permissions (role_id, permission_code)
SELECT r.id, p.code FROM roles r JOIN permissions p ON p.code = 'sessions.manage'
WHERE (r.name = 'Super Admin' AND r.protected_role = 1)
    OR (r.protected_role = 0 AND r.name IN ('Admin', 'Manager', 'Supervisor', 'Receptionist', 'Cashier'));
