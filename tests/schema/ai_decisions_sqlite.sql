-- SQLite version of src/php/migrations/ai_decisions_schema.sql, for unit tests.
CREATE TABLE IF NOT EXISTS ai_decisions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    case_ref TEXT NOT NULL,
    model TEXT NOT NULL,
    model_version TEXT NOT NULL,
    input_hash TEXT NOT NULL,
    output_json TEXT NOT NULL,
    rationale TEXT NOT NULL,
    confidence REAL NOT NULL,
    status TEXT NOT NULL DEFAULT 'proposed',
    decided_by INTEGER NULL,
    decision_reason TEXT NULL,
    final_output_json TEXT NULL,
    decided_at TEXT NULL,
    applied_by INTEGER NULL,
    applied_at TEXT NULL,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_ai_decisions_case ON ai_decisions (case_ref);
