CREATE TABLE IF NOT EXISTS retention_runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    policy_table TEXT NOT NULL,
    action TEXT NOT NULL,
    mode TEXT NOT NULL,
    affected INTEGER NOT NULL,
    held_skipped INTEGER NOT NULL,
    run_by INTEGER NOT NULL,
    run_at TEXT NOT NULL
);
