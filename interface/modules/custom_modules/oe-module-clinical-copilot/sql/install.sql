CREATE TABLE IF NOT EXISTS copilot_conversations (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    uuid BINARY(16) NOT NULL UNIQUE,
    patient_uuid BINARY(16) NOT NULL,
    user_id BIGINT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_patient_user (patient_uuid, user_id),
    INDEX idx_updated (updated_at)
);

CREATE TABLE IF NOT EXISTS copilot_messages (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    conversation_uuid BINARY(16) NOT NULL,
    role ENUM('user', 'assistant', 'system', 'tool') NOT NULL,
    content TEXT NOT NULL,
    tool_calls JSON DEFAULT NULL,
    tool_results JSON DEFAULT NULL,
    source_citations JSON DEFAULT NULL,
    verification_status ENUM('passed', 'failed', 'partial', 'skipped') DEFAULT NULL,
    tokens_input INT DEFAULT NULL,
    tokens_output INT DEFAULT NULL,
    latency_ms INT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_conversation (conversation_uuid),
    INDEX idx_created (created_at)
);

CREATE TABLE IF NOT EXISTS copilot_feedback (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    request_id VARCHAR(255) NOT NULL,
    conversation_uuid BINARY(16) DEFAULT NULL,
    user_id BIGINT NOT NULL,
    rating ENUM('up', 'down') NOT NULL,
    comment TEXT DEFAULT NULL,
    verification_status ENUM('passed', 'failed', 'partial', 'skipped') DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_request_id (request_id),
    INDEX idx_user (user_id),
    INDEX idx_created (created_at)
);

CREATE TABLE IF NOT EXISTS copilot_audit_log (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    patient_uuid BINARY(16) NOT NULL,
    action ENUM('query', 'tool_call', 'llm_call', 'verification', 'error') NOT NULL,
    detail JSON NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_patient (patient_uuid),
    INDEX idx_user_action (user_id, action),
    INDEX idx_created (created_at)
);
