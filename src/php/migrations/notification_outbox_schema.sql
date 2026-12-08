-- Notifications recorded by modules for delivery (see Core\NotificationOutbox).
-- Rows start 'pending'. A delivery worker marks them 'sent' or 'failed'.
CREATE TABLE IF NOT EXISTS notification_outbox (
    id INT AUTO_INCREMENT PRIMARY KEY,
    notification_type VARCHAR(100) NOT NULL,
    source_module VARCHAR(100) NOT NULL,
    user_id INT NULL,
    payload TEXT NOT NULL,
    status ENUM('pending', 'sent', 'failed') NOT NULL DEFAULT 'pending',
    attempts INT NOT NULL DEFAULT 0,
    last_error TEXT NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_notification_outbox_status (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
