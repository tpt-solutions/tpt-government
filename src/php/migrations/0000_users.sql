-- Core user accounts used by Core\Auth and Core\AuthController.
-- Runs first (the file name sorts before the other migrations).
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,           -- signed, to match foreign keys in the other migrations
    email VARCHAR(255) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    name VARCHAR(255) NOT NULL,
    first_name VARCHAR(100) NULL,          -- used by the GDPR and MFA migrations
    last_name VARCHAR(100) NULL,
    role VARCHAR(20) NOT NULL DEFAULT 'user', -- used by the MFA and audit migrations
    roles JSON NULL,                       -- JSON array used by Core\Auth, e.g. ["user"] or ["admin","user"]
    -- TODO(P1): reconcile role/roles and name/first_name/last_name with one model
    department VARCHAR(100) NULL,
    active BOOLEAN NOT NULL DEFAULT TRUE,
    email_verified BOOLEAN NOT NULL DEFAULT FALSE,
    last_login DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
