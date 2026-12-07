-- Workflow state for Core\Workflow\WorkflowManager (used by the Building Consents module).
-- Keyed by (workflow_type, instance_id). Named workflow_states and workflow_state_transitions so
-- they do not clash with Core\WorkflowEngine, which uses workflow_instances and workflow_transitions.
CREATE TABLE IF NOT EXISTS workflow_states (
    id INT AUTO_INCREMENT PRIMARY KEY,
    workflow_type VARCHAR(100) NOT NULL,
    instance_id VARCHAR(100) NOT NULL,
    current_state VARCHAR(100) NOT NULL,
    initial_data TEXT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NULL,
    UNIQUE KEY uq_workflow_instance (workflow_type, instance_id),
    INDEX idx_workflow_state (workflow_type, current_state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS workflow_state_transitions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    workflow_type VARCHAR(100) NOT NULL,
    instance_id VARCHAR(100) NOT NULL,
    from_state VARCHAR(100) NOT NULL,
    to_state VARCHAR(100) NOT NULL,
    transition_data TEXT NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_workflow_state_transitions_instance (workflow_type, instance_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
