-- KickSlot schema (MySQL/MariaDB, InnoDB, utf8mb4)
SET FOREIGN_KEY_CHECKS=0;
DROP TABLE IF EXISTS user_identities;
DROP TABLE IF EXISTS email_outbox;
DROP TABLE IF EXISTS notifications;
DROP TABLE IF EXISTS reviews;
DROP TABLE IF EXISTS payments;
DROP TABLE IF EXISTS booking_slots;
DROP TABLE IF EXISTS bookings;
DROP TABLE IF EXISTS blocked_slots;
DROP TABLE IF EXISTS courts;
DROP TABLE IF EXISTS sports;
DROP TABLE IF EXISTS arena_photos;
DROP TABLE IF EXISTS arenas;
DROP TABLE IF EXISTS users;
DROP TABLE IF EXISTS areas;
DROP TABLE IF EXISTS cities;
SET FOREIGN_KEY_CHECKS=1;

CREATE TABLE cities (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  active TINYINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE areas (
  id INT AUTO_INCREMENT PRIMARY KEY,
  city_id INT NOT NULL,
  name VARCHAR(80) NOT NULL,
  FOREIGN KEY (city_id) REFERENCES cities(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  email VARCHAR(190) NOT NULL UNIQUE,
  phone VARCHAR(30) NULL,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('player','owner','admin') NOT NULL DEFAULT 'player',
  banned TINYINT NOT NULL DEFAULT 0,
  no_show_count INT NOT NULL DEFAULT 0,
  whatsapp_ok TINYINT NOT NULL DEFAULT 0, -- 1 = the player agreed to WhatsApp messages
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_identities (
  provider VARCHAR(20) NOT NULL,
  sub VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  user_id INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (provider, sub),
  UNIQUE KEY uq_user_provider (user_id, provider),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE arenas (
  id INT AUTO_INCREMENT PRIMARY KEY,
  owner_id INT NOT NULL,
  area_id INT NOT NULL,
  name VARCHAR(120) NOT NULL,
  address VARCHAR(255) NULL,
  map_url VARCHAR(500) NULL,
  phone VARCHAR(30) NULL,
  whatsapp VARCHAR(20) NULL,
  description TEXT NULL,
  lat DECIMAL(9,6) NULL,
  lng DECIMAL(9,6) NULL,
  facilities VARCHAR(255) NOT NULL DEFAULT '',
  open_hour TINYINT NOT NULL,
  close_hour TINYINT NOT NULL, -- exclusive, may be above 24
  online_discount_pct TINYINT NOT NULL DEFAULT 10,
  deposit_rs INT NOT NULL DEFAULT 500,
  status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  reject_reason VARCHAR(500) NULL,
  rating_avg DECIMAL(2,1) NOT NULL DEFAULT 0,
  rating_count INT NOT NULL DEFAULT 0,
  google_rating DECIMAL(2,1) NULL,
  google_count INT NULL,
  link_url VARCHAR(500) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (owner_id) REFERENCES users(id),
  FOREIGN KEY (area_id) REFERENCES areas(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE arena_photos (
  id INT AUTO_INCREMENT PRIMARY KEY,
  arena_id INT NOT NULL,
  path VARCHAR(255) NOT NULL,
  FOREIGN KEY (arena_id) REFERENCES arenas(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sports (
  id INT AUTO_INCREMENT PRIMARY KEY,
  slug VARCHAR(30) NOT NULL UNIQUE,
  name VARCHAR(40) NOT NULL,
  unit ENUM('turf','net','court','table') NOT NULL,
  sort TINYINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE courts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  arena_id INT NOT NULL,
  sport_id INT NOT NULL DEFAULT 1,
  name VARCHAR(80) NOT NULL,
  base_price INT NOT NULL,
  peak_price INT NULL,
  peak_start TINYINT NULL,
  peak_end TINYINT NULL, -- exclusive
  active TINYINT NOT NULL DEFAULT 1, -- 0 = soft-hidden (deleted court that has history)
  FOREIGN KEY (arena_id) REFERENCES arenas(id) ON DELETE CASCADE,
  FOREIGN KEY (sport_id) REFERENCES sports(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE blocked_slots (
  id INT AUTO_INCREMENT PRIMARY KEY,
  court_id INT NOT NULL,
  slot_date DATE NOT NULL,
  hour TINYINT NOT NULL,
  reason VARCHAR(255) NULL,
  UNIQUE KEY uq_blocked (court_id, slot_date, hour),
  FOREIGN KEY (court_id) REFERENCES courts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE bookings (
  id INT AUTO_INCREMENT PRIMARY KEY,
  player_id INT NOT NULL,
  court_id INT NOT NULL,
  slot_date DATE NOT NULL,
  hours VARCHAR(60) NOT NULL DEFAULT '', -- comma list of booked hours, e.g. '18,19'
  payment_mode ENUM('online','ground') NOT NULL,
  total_rs INT NOT NULL,
  pay_now_rs INT NOT NULL,
  due_at_ground_rs INT NOT NULL,
  status ENUM('pending_payment','confirmed','cancelled','expired','completed','no_show') NOT NULL,
  cash_received TINYINT NOT NULL DEFAULT 0,
  hold_expires_at DATETIME NULL,
  cancelled_by ENUM('player','owner') NULL,
  reminded_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_hold (status, hold_expires_at),
  FOREIGN KEY (player_id) REFERENCES users(id),
  FOREIGN KEY (court_id) REFERENCES courts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Rows exist only while the booking is pending_payment, confirmed, completed or no_show.
-- Deleted on cancel or expiry.
CREATE TABLE booking_slots (
  booking_id INT NOT NULL,
  court_id INT NOT NULL,
  slot_date DATE NOT NULL,
  hour TINYINT NOT NULL,
  UNIQUE KEY uq_slot (court_id, slot_date, hour),
  FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,
  FOREIGN KEY (court_id) REFERENCES courts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  booking_id INT NOT NULL,
  type ENUM('charge','refund') NOT NULL,
  amount_rs INT NOT NULL,
  gateway VARCHAR(20) NOT NULL,
  gateway_ref VARCHAR(64) NOT NULL UNIQUE,
  status ENUM('initiated','success','failed') NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (booking_id) REFERENCES bookings(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE reviews (
  id INT AUTO_INCREMENT PRIMARY KEY,
  booking_id INT NOT NULL UNIQUE,
  arena_id INT NOT NULL,
  player_id INT NOT NULL,
  stars TINYINT NOT NULL,
  body TEXT NULL,
  hidden TINYINT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (booking_id) REFERENCES bookings(id),
  FOREIGN KEY (arena_id) REFERENCES arenas(id),
  FOREIGN KEY (player_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notifications (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  body VARCHAR(500) NOT NULL,
  kind VARCHAR(40) NOT NULL DEFAULT 'info',
  link VARCHAR(255) NULL,
  read_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_user (user_id, read_at),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE whatsapp_outbox (
  id INT AUTO_INCREMENT PRIMARY KEY,
  booking_id INT NOT NULL,
  to_phone VARCHAR(20) NOT NULL,
  params TEXT NOT NULL, -- JSON values for the message template
  attempts INT NOT NULL DEFAULT 0,
  last_error VARCHAR(500) NULL,
  wa_id VARCHAR(190) NULL, -- Meta's id for the message
  sent_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_wa_pending (sent_at, attempts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE email_outbox (
  id INT AUTO_INCREMENT PRIMARY KEY,
  to_email VARCHAR(190) NOT NULL,
  subject VARCHAR(255) NOT NULL,
  body TEXT NOT NULL,
  kind VARCHAR(40) NOT NULL DEFAULT 'other',
  ref_id INT NULL,
  attempts INT NOT NULL DEFAULT 0,
  last_error VARCHAR(500) NULL,
  sent_at DATETIME NULL,
  skipped_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_pending (sent_at, skipped_at, attempts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
