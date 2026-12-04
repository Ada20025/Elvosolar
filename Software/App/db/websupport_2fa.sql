-- =============================================================================
--  ElvoControll — WebSupport / phpMyAdmin: 2FA pre demo a admin@elvosolar.sk
-- =============================================================================
--  phpMyAdmin → vyber databázu → záložka SQL → vlož celé → Potvrdiť.
--  Skript sa dá spustiť opakovane a NIKDY nespadne na "Duplicate column name".
--  MySQL/MariaDB nepozná "ADD COLUMN IF NOT EXISTS", preto sa stĺpec
--  pridáva cez informačnú schému len vtedy, keď naozaj chýba.
-- =============================================================================

-- 1) Stĺpec email_verified — pridá sa len ak chýba
SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'users'
     AND COLUMN_NAME = 'email_verified'
);
SET @ddl := IF(@col_exists = 0,
  'ALTER TABLE users ADD COLUMN email_verified TINYINT DEFAULT 0',
  'SELECT ''stlpec email_verified uz existuje - preskakujem'' AS info'
);
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2) Demo a admin@elvosolar.sk = overený e-mail → prihlásenie bez kódu z mailu
UPDATE users SET email_verified = 1
 WHERE LOWER(email) IN ('demo@elvosolar.sk', 'admin@elvosolar.sk');

-- 3) Demo účet má rolu 'demo' a nikdy nie je zablokovaný
UPDATE users SET role = 'demo'
 WHERE LOWER(email) = 'demo@elvosolar.sk' AND role IN ('blocked', 'user');

-- 4) Admin práva pre admin@elvosolar.sk
UPDATE users SET role = 'admin'
 WHERE LOWER(email) = 'admin@elvosolar.sk';

-- 5) Kontrola
SELECT id, username, email, role, email_verified
  FROM users
 ORDER BY id ASC;
