ALTER TABLE bulk_import_logs
    ADD COLUMN file_hash CHAR(64) NULL,
    ADD KEY idx_bulk_import_logs_file_hash (file_hash);
