CREATE TABLE IF NOT EXISTS sidebar_menu_visibility (
    menu_key VARCHAR(120) NOT NULL PRIMARY KEY,
    parent_key VARCHAR(120) NULL,
    label VARCHAR(160) NOT NULL,
    is_visible TINYINT(1) NOT NULL DEFAULT 1,
    updated_by_user_id INT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_sidebar_visibility_user FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    KEY idx_sidebar_visibility_parent (parent_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
