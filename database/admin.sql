-- Применяется командой настройки из терминала; повторный запуск не заменяет данные каталога.
CREATE TABLE IF NOT EXISTS admin_accounts (
    id smallint PRIMARY KEY CHECK (id = 1),
    login varchar(64) NOT NULL UNIQUE CHECK (login ~ '^[a-zA-Z0-9_.-]{3,64}$'),
    password_hash varchar(255) NOT NULL,
    role varchar(10) NOT NULL DEFAULT 'admin' CHECK (role = 'admin'),
    active boolean NOT NULL DEFAULT true
);

-- Сохраняем время изменения каталога даже после удаления последнего или недавно изменённого шрифта.
CREATE TABLE IF NOT EXISTS catalog_state (
    id smallint PRIMARY KEY CHECK (id = 1),
    changed_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP
);
INSERT INTO catalog_state (id) VALUES (1) ON CONFLICT (id) DO NOTHING;

-- Одна форма может поменять местами характеристики двух начертаний или переместить два файла в рамках одной неделимой операции.
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = 'font_faces'::regclass
        AND conname = 'font_faces_font_id_weight_style_key' AND NOT condeferrable) THEN
        ALTER TABLE font_faces DROP CONSTRAINT font_faces_font_id_weight_style_key;
        ALTER TABLE font_faces ADD CONSTRAINT font_faces_font_id_weight_style_key
            UNIQUE (font_id, weight, style) DEFERRABLE INITIALLY DEFERRED;
    END IF;
    IF EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = 'font_files'::regclass
        AND conname = 'font_files_face_id_format_key' AND NOT condeferrable) THEN
        ALTER TABLE font_files DROP CONSTRAINT font_files_face_id_format_key;
        ALTER TABLE font_files ADD CONSTRAINT font_files_face_id_format_key
            UNIQUE (face_id, format) DEFERRABLE INITIALLY DEFERRED;
    END IF;
END;
$$;

-- Fixed-size, shared login budgets: slot 0 is global; remaining slots are hashed peer buckets.
-- No raw addresses are stored, and arbitrary traffic cannot create new rows.
CREATE TABLE IF NOT EXISTS admin_login_buckets (
    slot smallint PRIMARY KEY CHECK (slot BETWEEN 0 AND 4096),
    attempts smallint NOT NULL DEFAULT 0 CHECK (attempts BETWEEN 0 AND 30),
    expires_at bigint NOT NULL DEFAULT 0
);
INSERT INTO admin_login_buckets (slot)
SELECT generate_series(0, 4096) ON CONFLICT (slot) DO NOTHING;

-- Server-side JWT sessions. Login limits the active rows atomically.
CREATE TABLE IF NOT EXISTS admin_sessions (
    id char(32) PRIMARY KEY,
    account_id smallint NOT NULL REFERENCES admin_accounts(id) ON DELETE CASCADE,
    expires_at bigint NOT NULL,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp()
);
