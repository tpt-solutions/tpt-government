CREATE TABLE IF NOT EXISTS service_cases (
    case_ref TEXT PRIMARY KEY,
    service_id TEXT NOT NULL,
    state TEXT NOT NULL,
    data_json TEXT NOT NULL,
    created_by INTEGER NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS service_case_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    case_ref TEXT NOT NULL,
    from_state TEXT NULL,
    to_state TEXT NOT NULL,
    actor_id INTEGER NOT NULL,
    reason TEXT NULL,
    occurred_at TEXT NOT NULL
);
