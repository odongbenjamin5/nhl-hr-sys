ALTER TABLE employees
    ADD COLUMN phone_normalized VARCHAR(40)
        GENERATED ALWAYS AS (NULLIF(REGEXP_REPLACE(COALESCE(phone, ''), '[^0-9]', ''), '')) STORED,
    ADD COLUMN email_normalized VARCHAR(150)
        GENERATED ALWAYS AS (NULLIF(LOWER(TRIM(COALESCE(email, ''))), '')) STORED,
    ADD UNIQUE KEY uq_employees_phone_normalized (phone_normalized),
    ADD UNIQUE KEY uq_employees_email_normalized (email_normalized);
