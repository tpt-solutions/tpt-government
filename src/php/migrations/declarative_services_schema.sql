-- Cases for services declared as data (I1, Core\Declarative). The definition lives in a file;
-- these tables hold what citizens submitted and every state change.
CREATE TABLE IF NOT EXISTS service_cases (
    case_ref VARCHAR(64) NOT NULL,
    service_id VARCHAR(64) NOT NULL,
    state VARCHAR(64) NOT NULL,
    data_json JSON NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (case_ref),
    KEY idx_service_cases_service_state (service_id, state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS service_case_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    case_ref VARCHAR(64) NOT NULL,
    from_state VARCHAR(64) NULL,
    to_state VARCHAR(64) NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    reason TEXT NULL,
    occurred_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_service_case_events_case (case_ref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
