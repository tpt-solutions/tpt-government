-- AI-assisted decisions (I3). Nothing here changes a case; a person decides, then the change is applied.
-- The input is stored only as a hash. The output and rationale are stored so a reviewer can see why.
CREATE TABLE IF NOT EXISTS ai_decisions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    case_ref VARCHAR(64) NOT NULL,
    model VARCHAR(100) NOT NULL,
    model_version VARCHAR(50) NOT NULL,
    input_hash CHAR(64) NOT NULL,
    output_json JSON NOT NULL,
    rationale TEXT NOT NULL,
    confidence DECIMAL(5,4) NOT NULL,
    status ENUM('proposed','accepted','overridden') NOT NULL DEFAULT 'proposed',
    decided_by BIGINT UNSIGNED NULL,
    decision_reason TEXT NULL,
    final_output_json JSON NULL,
    decided_at TIMESTAMP NULL,
    applied_by BIGINT UNSIGNED NULL,
    applied_at TIMESTAMP NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_ai_decisions_case (case_ref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
