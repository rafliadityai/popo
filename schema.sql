CREATE DATABASE IF NOT EXISTS receiving_app CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE receiving_app;

CREATE TABLE users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(50) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  name VARCHAR(100) NOT NULL,
  role ENUM('operator','supervisor','admin') NOT NULL DEFAULT 'operator',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Kamus barcode pabrik -> ItemCode SAP
CREATE TABLE item_barcodes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  barcode VARCHAR(100) NOT NULL UNIQUE,
  item_code VARCHAR(50) NOT NULL,
  pack_qty INT UNSIGNED NOT NULL DEFAULT 1,
  source VARCHAR(20) NOT NULL DEFAULT 'manual',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX (item_code)
) ENGINE=InnoDB;

CREATE TABLE receivings (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  receiving_no VARCHAR(30) NOT NULL UNIQUE,
  po_doc_entry INT UNSIGNED NOT NULL,
  po_doc_num INT UNSIGNED NOT NULL,
  card_code VARCHAR(30) NOT NULL,
  card_name VARCHAR(150) NOT NULL,
  num_at_card VARCHAR(100) NULL,
  status ENUM('scanning','pending_approval','approved','pushing','pushed','failed','cancelled') NOT NULL DEFAULT 'scanning',
  created_by INT UNSIGNED NOT NULL,
  approved_by INT UNSIGNED NULL,
  approved_at DATETIME NULL,
  approval_note TEXT NULL,
  sap_doc_entry INT UNSIGNED NULL,
  sap_doc_num INT UNSIGNED NULL,
  pushed_at DATETIME NULL,
  push_error TEXT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX (po_doc_entry, status),
  FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE receiving_lines (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  receiving_id INT UNSIGNED NOT NULL,
  po_line_num INT UNSIGNED NOT NULL,
  item_code VARCHAR(50) NOT NULL,
  item_name VARCHAR(200) NOT NULL,
  qty_po DECIMAL(15,3) NOT NULL,
  qty_scanned DECIMAL(15,3) NOT NULL DEFAULT 0,
  whs_code VARCHAR(20) NULL,
  UNIQUE (receiving_id, po_line_num),
  INDEX (item_code),
  FOREIGN KEY (receiving_id) REFERENCES receivings(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE scan_logs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  receiving_id INT UNSIGNED NOT NULL,
  receiving_line_id INT UNSIGNED NULL,
  barcode VARCHAR(100) NOT NULL,
  item_code VARCHAR(50) NULL,
  qty DECIMAL(15,3) NOT NULL DEFAULT 1,
  result ENUM('ok','over','unknown_barcode','not_in_po') NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  scanned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  undone_at DATETIME NULL,
  INDEX (receiving_id, scanned_at),
  FOREIGN KEY (receiving_id) REFERENCES receivings(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE sap_sync_logs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  receiving_id INT UNSIGNED NULL,
  action VARCHAR(30) NOT NULL,
  http_status SMALLINT NULL,
  request_body LONGTEXT NULL,
  response_body LONGTEXT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE activity_logs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  receiving_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  action VARCHAR(40) NOT NULL,
  note VARCHAR(255) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX (receiving_id, created_at),
  FOREIGN KEY (receiving_id) REFERENCES receivings(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB;
