-- Log of retention runs (I9). A dry run writes nothing; each live run writes one row per policy.
CREATE TABLE IF NOT EXISTS retention_runs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    policy_table VARCHAR(64) NOT NULL,
    action VARCHAR(16) NOT NULL,
    mode VARCHAR(16) NOT NULL,
    affected INT UNSIGNED NOT NULL,
    held_skipped INT UNSIGNED NOT NULL,
    run_by BIGINT UNSIGNED NOT NULL,
    run_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
