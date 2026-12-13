-- Adds WhatsApp booking messages. Run once on an existing database (phpMyAdmin > SQL). Keeps all data.
CREATE TABLE IF NOT EXISTS whatsapp_outbox (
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
ALTER TABLE users ADD COLUMN whatsapp_ok TINYINT NOT NULL DEFAULT 0 AFTER no_show_count;
