-- Theme codes are listed in app/Themes.php. NULL on a user means "same as the business".
ALTER TABLE properties ADD COLUMN theme VARCHAR(20) NOT NULL DEFAULT 'evergreen';
ALTER TABLE users ADD COLUMN theme VARCHAR(20) NULL;
