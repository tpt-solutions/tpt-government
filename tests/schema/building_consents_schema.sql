-- Test schema for the Building Consents module (SQLite syntax).
--
-- Columns are taken from the INSERT, UPDATE and SELECT statements in
-- src/php/modules/BuildingConsents/. No migration creates these tables yet
-- (see todo.md, Building Consents). Keep this file in step with the module's SQL
-- until a real migration exists.

CREATE TABLE IF NOT EXISTS building_consent_applications (
    application_id TEXT PRIMARY KEY,
    project_name TEXT NOT NULL,
    project_type TEXT,
    property_address TEXT,
    property_type TEXT,
    owner_id INTEGER,
    applicant_id INTEGER,
    architect_id INTEGER,
    contractor_id INTEGER,
    building_consent_type TEXT,
    estimated_cost REAL,
    floor_area REAL,
    storeys INTEGER,
    status TEXT NOT NULL DEFAULT 'draft',
    documents TEXT,
    requirements TEXT,
    notes TEXT,
    lodgement_date TEXT,
    consent_number TEXT,
    decision_date TEXT,
    expiry_date TEXT,
    conditions TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS building_fees (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    application_id TEXT NOT NULL,
    fee_type TEXT NOT NULL,
    amount REAL NOT NULL,
    description TEXT,
    due_date TEXT,
    invoice_number TEXT,
    status TEXT NOT NULL DEFAULT 'pending',
    payment_date TEXT,
    payment_method TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS building_compliance (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    application_id TEXT NOT NULL,
    requirement_type TEXT NOT NULL,
    description TEXT,
    due_date TEXT,
    status TEXT NOT NULL DEFAULT 'pending',
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS building_inspections (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    application_id TEXT NOT NULL,
    inspection_type TEXT NOT NULL,
    scheduled_date TEXT,
    actual_date TEXT,
    status TEXT NOT NULL DEFAULT 'scheduled',
    notes TEXT,
    follow_up_date TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS building_certificates (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    application_id TEXT NOT NULL,
    certificate_type TEXT NOT NULL,
    certificate_number TEXT NOT NULL UNIQUE,
    issue_date TEXT,
    issued_date TEXT,
    expiry_date TEXT,
    conditions TEXT,
    limitations TEXT,
    status TEXT NOT NULL DEFAULT 'issued',
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);

-- Workflow state for Core\Workflow\WorkflowManager. Same shape as
-- src/php/migrations/workflow_schema.sql.
CREATE TABLE IF NOT EXISTS workflow_instances (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    workflow_type TEXT NOT NULL,
    instance_id TEXT NOT NULL,
    current_state TEXT NOT NULL,
    initial_data TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT,
    UNIQUE (workflow_type, instance_id)
);

CREATE TABLE IF NOT EXISTS workflow_transitions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    workflow_type TEXT NOT NULL,
    instance_id TEXT NOT NULL,
    from_state TEXT NOT NULL,
    to_state TEXT NOT NULL,
    transition_data TEXT,
    created_at TEXT NOT NULL
);
