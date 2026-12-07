-- Test schema for the Traffic and Parking module (SQLite syntax).
--
-- Mirrors the $tables definition in src/php/modules/TrafficParking/TrafficParkingModule.php.
-- No migration creates these tables yet (see todo.md, Traffic and Parking). Keep this file
-- in step with $tables until a real migration exists.

CREATE TABLE IF NOT EXISTS traffic_tickets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ticket_number TEXT NOT NULL UNIQUE,
    license_plate TEXT NOT NULL,
    vehicle_make TEXT,
    vehicle_model TEXT,
    vehicle_year INTEGER,
    violation_type TEXT NOT NULL,
    violation_code TEXT NOT NULL,
    violation_description TEXT,
    location TEXT,
    date_time TEXT NOT NULL,
    officer_id INTEGER NOT NULL,
    officer_name TEXT,
    fine_amount REAL NOT NULL,
    points_assessment INTEGER DEFAULT 0,
    status TEXT DEFAULT 'issued',
    due_date TEXT NOT NULL,
    payment_date TEXT,
    appeal_deadline TEXT NOT NULL,
    court_date TEXT,
    court_outcome TEXT,
    notes TEXT,
    evidence_photos TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS parking_violations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    violation_number TEXT NOT NULL UNIQUE,
    license_plate TEXT NOT NULL,
    violation_type TEXT NOT NULL,
    violation_code TEXT NOT NULL,
    location TEXT NOT NULL,
    zone_type TEXT,
    date_time TEXT NOT NULL,
    officer_id INTEGER,
    fine_amount REAL NOT NULL,
    status TEXT DEFAULT 'issued',
    due_date TEXT NOT NULL,
    payment_date TEXT,
    appeal_deadline TEXT NOT NULL,
    tow_date TEXT,
    tow_location TEXT,
    tow_fee REAL DEFAULT 0.00,
    evidence_photos TEXT,
    notes TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS ticket_appeals (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ticket_number TEXT NOT NULL,
    ticket_type TEXT NOT NULL,
    appellant_name TEXT NOT NULL,
    appellant_email TEXT,
    appellant_phone TEXT,
    appeal_reason TEXT NOT NULL,
    appeal_evidence TEXT,
    status TEXT DEFAULT 'submitted',
    hearing_date TEXT,
    decision_date TEXT,
    decision TEXT,
    reviewed_by INTEGER,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS driver_license_points (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    license_number TEXT NOT NULL,
    driver_name TEXT NOT NULL,
    total_points INTEGER DEFAULT 0,
    suspension_threshold INTEGER DEFAULT 12,
    last_violation_date TEXT,
    suspension_date TEXT,
    reinstatement_date TEXT,
    status TEXT DEFAULT 'active',
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS court_integrations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ticket_number TEXT NOT NULL,
    ticket_type TEXT NOT NULL,
    court_case_number TEXT,
    court_name TEXT,
    judge_name TEXT,
    hearing_date TEXT,
    outcome TEXT,
    fine_reduction REAL DEFAULT 0.00,
    points_reduction INTEGER DEFAULT 0,
    sync_status TEXT DEFAULT 'pending',
    last_sync TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);
