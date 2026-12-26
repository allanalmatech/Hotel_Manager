CREATE TABLE departments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    name VARCHAR(100) NOT NULL,
    UNIQUE (property_id, id),
    UNIQUE (property_id, name),
    FOREIGN KEY (property_id) REFERENCES properties(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE outlets (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    department_id INT UNSIGNED NOT NULL,
    name VARCHAR(100) NOT NULL,
    UNIQUE (property_id, id),
    UNIQUE (property_id, department_id, name),
    FOREIGN KEY (property_id, department_id) REFERENCES departments(property_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE users
    ADD COLUMN department_id INT UNSIGNED NULL,
    ADD COLUMN outlet_id INT UNSIGNED NULL,
    ADD CONSTRAINT users_one_location CHECK (department_id IS NULL OR outlet_id IS NULL),
    ADD CONSTRAINT users_department FOREIGN KEY (property_id, department_id) REFERENCES departments(property_id, id),
    ADD CONSTRAINT users_outlet FOREIGN KEY (property_id, outlet_id) REFERENCES outlets(property_id, id);
