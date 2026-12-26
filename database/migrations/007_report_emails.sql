ALTER TABLE properties ADD COLUMN mail_checked_at DATETIME NULL;

-- An address gets nothing but the question until its owner has confirmed it.
CREATE TABLE report_recipients (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    email VARCHAR(190) NOT NULL,
    stop_key CHAR(32) NOT NULL,
    confirm_hash CHAR(64) NULL,
    confirm_expires DATETIME NULL,
    asked_at DATETIME NULL,
    confirmed_at DATETIME NULL,
    stopped_at DATETIME NULL,
    UNIQUE (property_id, email),
    FOREIGN KEY (property_id) REFERENCES properties(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The report is made with the permissions of the person who set it up.
CREATE TABLE report_schedules (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    report VARCHAR(20) NOT NULL,
    categories VARCHAR(1200) NOT NULL DEFAULT '[]',
    frequency VARCHAR(10) NOT NULL,
    send_day TINYINT UNSIGNED NOT NULL,
    send_hour TINYINT UNSIGNED NOT NULL,
    attach_pdf TINYINT NOT NULL DEFAULT 1,
    active TINYINT NOT NULL DEFAULT 1,
    problem VARCHAR(200) NOT NULL DEFAULT '',
    next_run DATETIME NOT NULL,
    created_by INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    removed_at DATETIME NULL,
    KEY (active, next_run),
    FOREIGN KEY (property_id) REFERENCES properties(id),
    FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE report_schedule_recipients (
    schedule_id INT UNSIGNED NOT NULL,
    recipient_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (schedule_id, recipient_id),
    FOREIGN KEY (schedule_id) REFERENCES report_schedules(id),
    FOREIGN KEY (recipient_id) REFERENCES report_recipients(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row for each report, period and address, so a period is never sent twice by accident.
CREATE TABLE report_sends (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    schedule_id INT UNSIGNED NOT NULL,
    recipient_id INT UNSIGNED NOT NULL,
    period_from DATE NOT NULL,
    period_to DATE NOT NULL,
    status ENUM('waiting', 'sent', 'failed') NOT NULL DEFAULT 'waiting',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    next_try DATETIME NOT NULL,
    sent_at DATETIME NULL,
    problem VARCHAR(200) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (schedule_id, recipient_id, period_from, period_to),
    KEY (status, next_try),
    FOREIGN KEY (schedule_id) REFERENCES report_schedules(id),
    FOREIGN KEY (recipient_id) REFERENCES report_recipients(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO permissions (code) SELECT 'reports.send' FROM installation WHERE id = 1 AND installed_at IS NOT NULL;

INSERT INTO role_permissions (role_id, permission_code)
SELECT r.id, p.code FROM roles r JOIN permissions p ON p.code = 'reports.send'
WHERE (r.name = 'Super Admin' AND r.protected_role = 1) OR (r.name = 'Admin' AND r.protected_role = 0);
