ALTER TABLE lists ADD INDEX idx_pid_type_active (pid, type, activity);
ALTER TABLE prescriptions ADD INDEX idx_patient_active (patient_id, active);
ALTER TABLE procedure_result ADD INDEX idx_report_id (procedure_report_id);
ALTER TABLE immunizations ADD INDEX idx_patient_date (patient_id, administered_date);
ALTER TABLE form_encounter ADD INDEX idx_pid_date (pid, date);
