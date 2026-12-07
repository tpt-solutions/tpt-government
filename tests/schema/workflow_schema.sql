-- Workflow state for Core\Workflow\WorkflowManager (SQLite syntax). Same shape as
-- src/php/migrations/workflow_schema.sql. Loaded by the module tests that use WorkflowManager.
CREATE TABLE IF NOT EXISTS workflow_states (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    workflow_type TEXT NOT NULL,
    instance_id TEXT NOT NULL,
    current_state TEXT NOT NULL,
    initial_data TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT,
    UNIQUE (workflow_type, instance_id)
);

CREATE TABLE IF NOT EXISTS workflow_state_transitions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    workflow_type TEXT NOT NULL,
    instance_id TEXT NOT NULL,
    from_state TEXT NOT NULL,
    to_state TEXT NOT NULL,
    transition_data TEXT,
    created_at TEXT NOT NULL
);
