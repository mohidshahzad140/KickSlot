-- Adds "Continue with Google / DoMailit". Run once on an existing database (phpMyAdmin > SQL). Keeps all data.
CREATE TABLE IF NOT EXISTS user_identities (
  provider VARCHAR(20) NOT NULL,
  sub VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  user_id INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (provider, sub),
  UNIQUE KEY uq_user_provider (user_id, provider),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
