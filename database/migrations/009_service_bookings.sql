-- Scheduling foundation: exclusive or shared resources, UTC intervals and scoped bookings.
CREATE TABLE service_resources (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    outlet_id INT UNSIGNED NOT NULL,
    name VARCHAR(100) NOT NULL,
    capacity SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    active TINYINT NOT NULL DEFAULT 1,
    UNIQUE (property_id, outlet_id, id),
    UNIQUE (property_id, outlet_id, name),
    CONSTRAINT service_resource_capacity CHECK (capacity > 0),
    CONSTRAINT service_resource_active CHECK (active IN (0, 1)),
    FOREIGN KEY (property_id, outlet_id) REFERENCES outlets(property_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE service_bookings (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    outlet_id INT UNSIGNED NOT NULL,
    resource_id INT UNSIGNED NOT NULL,
    request_key CHAR(32) NOT NULL,
    guest VARCHAR(100) NOT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    seats SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    status VARCHAR(12) NOT NULL DEFAULT 'booked',
    created_by INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (property_id, request_key),
    KEY service_booking_interval (resource_id, status, starts_at, ends_at),
    CONSTRAINT service_booking_interval_valid CHECK (ends_at > starts_at),
    CONSTRAINT service_booking_seats CHECK (seats > 0),
    CONSTRAINT service_booking_status CHECK (status IN ('booked', 'in', 'completed', 'cancelled', 'no_show')),
    FOREIGN KEY (property_id, outlet_id, resource_id) REFERENCES service_resources(property_id, outlet_id, id),
    FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
