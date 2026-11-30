CREATE DATABASE IF NOT EXISTS amck_compound
 CHARACTER SET utf8mb4
 COLLATE utf8mb4_unicode_ci;

USE amck_compound;
CREATE TABLE IF NOT EXISTS units (
  id VARCHAR(40) PRIMARY KEY,
  number VARCHAR(20) NOT NULL UNIQUE,
  floors INT NULL,
  bedrooms INT NULL,
  bathrooms INT NULL,
  notes VARCHAR(300) NOT NULL DEFAULT '',
  rent DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  due_day INT NOT NULL DEFAULT 1,
  occupancy ENUM('occupied', 'vacant') NOT NULL DEFAULT 'vacant',
  due_date DATE NULL,
  last_paid_on DATE NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS tenants (
  id VARCHAR(40) PRIMARY KEY,
  unit_id VARCHAR(40) NOT NULL,
  name VARCHAR(80) NOT NULL,
  mobile VARCHAR(20) NOT NULL,
  email VARCHAR(80) NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_tenants_unit
    FOREIGN KEY (unit_id) REFERENCES units(id)
    ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS payments (
  id VARCHAR(40) PRIMARY KEY,
  unit_id VARCHAR(40) NOT NULL,
  unit_number VARCHAR(20) NOT NULL,
  tenants TEXT NOT NULL,
  amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  due_date DATE NOT NULL,
  paid_on DATE NOT NULL,
  created_at BIGINT NOT NULL,
  CONSTRAINT fk_payments_unit
    FOREIGN KEY (unit_id) REFERENCES units(id)
    ON DELETE CASCADE
);

ALTER TABLE units   ADD COLUMN share_token CHAR(32) NULL UNIQUE;
ALTER TABLE tenants ADD COLUMN moved_out_unit_id INT NULL;

CREATE TABLE IF NOT EXISTS unit_photos (
  photo_id   INT AUTO_INCREMENT PRIMARY KEY,
  unit_id    INT NOT NULL,
  token      CHAR(32) NOT NULL UNIQUE,
  image_data MEDIUMBLOB NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_unit_photos_unit (unit_id),
  CONSTRAINT fk_unit_photos_unit FOREIGN KEY (unit_id)
    REFERENCES units(unit_id) ON DELETE CASCADE
) ENGINE=InnoDB;