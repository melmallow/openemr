-- copilot_feedback: physician thumbs-up/down ratings keyed by tracer request_id.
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

-- Optional query-performance indexes for Clinical Co-Pilot tool paths.
-- Safe to re-run: each ALTER is skipped when the index name already exists.

SET @schema_db = DATABASE();

SET @exist := (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @schema_db AND table_name = 'lists' AND index_name = 'idx_pid_type_active');
SET @stmt := IF(@exist = 0, 'ALTER TABLE lists ADD INDEX idx_pid_type_active (pid, type, activity)', 'SELECT 1');
PREPARE idx_lists FROM @stmt;
EXECUTE idx_lists;
DEALLOCATE PREPARE idx_lists;

SET @exist := (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @schema_db AND table_name = 'prescriptions' AND index_name = 'idx_patient_active');
SET @stmt := IF(@exist = 0, 'ALTER TABLE prescriptions ADD INDEX idx_patient_active (patient_id, active)', 'SELECT 1');
PREPARE idx_rx FROM @stmt;
EXECUTE idx_rx;
DEALLOCATE PREPARE idx_rx;

SET @exist := (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @schema_db AND table_name = 'procedure_result' AND index_name = 'idx_report_id');
SET @stmt := IF(@exist = 0, 'ALTER TABLE procedure_result ADD INDEX idx_report_id (procedure_report_id)', 'SELECT 1');
PREPARE idx_proc FROM @stmt;
EXECUTE idx_proc;
DEALLOCATE PREPARE idx_proc;

SET @exist := (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @schema_db AND table_name = 'immunizations' AND index_name = 'idx_patient_date');
SET @stmt := IF(@exist = 0, 'ALTER TABLE immunizations ADD INDEX idx_patient_date (patient_id, administered_date)', 'SELECT 1');
PREPARE idx_imm FROM @stmt;
EXECUTE idx_imm;
DEALLOCATE PREPARE idx_imm;

SET @exist := (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @schema_db AND table_name = 'form_encounter' AND index_name = 'idx_pid_date');
SET @stmt := IF(@exist = 0, 'ALTER TABLE form_encounter ADD INDEX idx_pid_date (pid, date)', 'SELECT 1');
PREPARE idx_enc FROM @stmt;
EXECUTE idx_enc;
DEALLOCATE PREPARE idx_enc;
