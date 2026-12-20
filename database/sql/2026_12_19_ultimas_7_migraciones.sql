-- =============================================================================
-- DTW 2.0 · Migraciones 1 a 6 de las últimas 7, en SQL idempotente (phpMyAdmin)
-- -----------------------------------------------------------------------------
-- Aplica en orden las 6 migraciones de ESTRUCTURA más recientes:
--   1) 2026_12_13_000000  quotes.currency
--   2) 2026_12_13_000100  tabla bank_accounts
--   3) 2026_12_13_000200  quotes.bank_account_id (+ índice + FK) y cuenta inicial
--   4) 2026_12_14_000000  quote_items.included_in_item_id (+ índice)
--   5) 2026_12_14_000100  quotes.show_item_quantities
--   6) 2026_12_14_000200  tabla task_activities
--   7) Registro de esas 6 en `migrations` (un solo lote)
--
-- La séptima migración (2026_12_19_000100, la de DATOS: pasar
-- `tasks.description` al checklist) NO se hace con SQL: se ejecuta entrando a
--   /tareas/descripciones-a-actividades
-- con sesión de administrador. Esa URL corre el comando de Laravel y registra
-- la migración en `migrations`.
--
-- · Cada paso revisa `information_schema` antes de crear tablas, columnas,
--   índices y llaves: si ya existe, no hace nada. Se puede correr varias veces.
-- · Pega TODO el archivo de una vez en phpMyAdmin -> pestaña SQL -> Continuar.
-- · Haz un respaldo de la base antes de correrlo.
-- =============================================================================

SET NAMES utf8mb4;

-- -----------------------------------------------------------------------------
-- 1) 2026_12_13_000000_add_currency_to_quotes_table -> quotes.currency
-- -----------------------------------------------------------------------------
SET @sql = IF((
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quotes' AND COLUMN_NAME = 'currency'
) = 0,
'ALTER TABLE `quotes` ADD COLUMN `currency` varchar(3) NOT NULL DEFAULT ''MXN'' COMMENT ''MXN o USD: moneda en la que se cotizan los conceptos'' AFTER `amount_usd`',
'DO 0');
PREPARE dtw_stmt FROM @sql;
EXECUTE dtw_stmt;
DEALLOCATE PREPARE dtw_stmt;

-- -----------------------------------------------------------------------------
-- 2) 2026_12_13_000100_create_bank_accounts_table
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `bank_accounts` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `bank_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Banco donde está la cuenta',
  `account_holder` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Nombre del beneficiario',
  `account_number` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Número de cuenta (opcional si hay CLABE)',
  `clabe` varchar(18) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'CLABE interbancaria de 18 dígitos',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 3) 2026_12_13_000200_add_bank_account_id_to_quotes_table
--    columna + índice + llave foránea + cuenta que estaba fija en la vista
-- -----------------------------------------------------------------------------
SET @sql = IF((
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quotes' AND COLUMN_NAME = 'bank_account_id'
) = 0,
'ALTER TABLE `quotes` ADD COLUMN `bank_account_id` bigint unsigned DEFAULT NULL COMMENT ''Cuenta que se imprime cuando show_bank_info está activo'' AFTER `show_bank_info`',
'DO 0');
PREPARE dtw_stmt FROM @sql;
EXECUTE dtw_stmt;
DEALLOCATE PREPARE dtw_stmt;

SET @sql = IF((
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quotes'
    AND COLUMN_NAME = 'bank_account_id' AND SEQ_IN_INDEX = 1
) = 0,
'ALTER TABLE `quotes` ADD INDEX `quotes_bank_account_id_foreign` (`bank_account_id`)',
'DO 0');
PREPARE dtw_stmt FROM @sql;
EXECUTE dtw_stmt;
DEALLOCATE PREPARE dtw_stmt;

SET @sql = IF((
  SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'quotes'
    AND CONSTRAINT_NAME = 'quotes_bank_account_id_foreign' AND CONSTRAINT_TYPE = 'FOREIGN KEY'
) = 0,
'ALTER TABLE `quotes` ADD CONSTRAINT `quotes_bank_account_id_foreign` FOREIGN KEY (`bank_account_id`) REFERENCES `bank_accounts` (`id`) ON DELETE SET NULL',
'DO 0');
PREPARE dtw_stmt FROM @sql;
EXECUTE dtw_stmt;
DEALLOCATE PREPARE dtw_stmt;

INSERT INTO `bank_accounts` (`bank_name`, `account_holder`, `account_number`, `clabe`, `created_at`, `updated_at`)
SELECT 'NU México', 'Miguel Osvaldo Vázquez Rodríguez', '00017049244', '638180000170492445', NOW(), NOW()
WHERE NOT EXISTS (
  SELECT 1 FROM `bank_accounts`
  WHERE `clabe` = '638180000170492445' OR `account_number` = '00017049244'
);

UPDATE `quotes`
SET `bank_account_id` = (
  SELECT `id` FROM `bank_accounts`
  WHERE `clabe` = '638180000170492445' OR `account_number` = '00017049244'
  ORDER BY `id` LIMIT 1
)
WHERE `show_bank_info` = 1
  AND `bank_account_id` IS NULL;

-- -----------------------------------------------------------------------------
-- 4) 2026_12_14_000000_add_included_in_item_id_to_quote_items
-- -----------------------------------------------------------------------------
SET @sql = IF((
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quote_items' AND COLUMN_NAME = 'included_in_item_id'
) = 0,
'ALTER TABLE `quote_items` ADD COLUMN `included_in_item_id` bigint unsigned DEFAULT NULL COMMENT ''Concepto con precio que incluye a este (misma cotización)'' AFTER `unit_price`',
'DO 0');
PREPARE dtw_stmt FROM @sql;
EXECUTE dtw_stmt;
DEALLOCATE PREPARE dtw_stmt;

SET @sql = IF((
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quote_items'
    AND INDEX_NAME = 'quote_items_included_in_item_id_index'
) = 0,
'ALTER TABLE `quote_items` ADD INDEX `quote_items_included_in_item_id_index` (`included_in_item_id`)',
'DO 0');
PREPARE dtw_stmt FROM @sql;
EXECUTE dtw_stmt;
DEALLOCATE PREPARE dtw_stmt;

-- -----------------------------------------------------------------------------
-- 5) 2026_12_14_000100_add_show_item_quantities_to_quotes_table
-- -----------------------------------------------------------------------------
SET @sql = IF((
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quotes' AND COLUMN_NAME = 'show_item_quantities'
) = 0,
'ALTER TABLE `quotes` ADD COLUMN `show_item_quantities` tinyint(1) NOT NULL DEFAULT 1 COMMENT ''Imprime cantidad y precio unitario de los conceptos'' AFTER `show_tax_breakdown`',
'DO 0');
PREPARE dtw_stmt FROM @sql;
EXECUTE dtw_stmt;
DEALLOCATE PREPARE dtw_stmt;

-- -----------------------------------------------------------------------------
-- 6) 2026_12_14_000200_create_task_activities_table
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `task_activities` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `task_id` bigint unsigned NOT NULL,
  `title` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_done` tinyint(1) NOT NULL DEFAULT 0,
  `sort_order` int unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `task_activities_task_id_sort_order_index` (`task_id`, `sort_order`),
  CONSTRAINT `task_activities_task_id_foreign` FOREIGN KEY (`task_id`) REFERENCES `tasks` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 7) Registrar en `migrations` las 6 migraciones de estructura que falten
--    (mismo lote). La séptima, 2026_12_19_000100, la registra la URL
--    /tareas/descripciones-a-actividades al ejecutar el comando.
-- -----------------------------------------------------------------------------
SET @batch := (SELECT COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT m.`name`, @batch
FROM (
  SELECT '2026_12_13_000000_add_currency_to_quotes_table' AS `name`
  UNION ALL SELECT '2026_12_13_000100_create_bank_accounts_table'
  UNION ALL SELECT '2026_12_13_000200_add_bank_account_id_to_quotes_table'
  UNION ALL SELECT '2026_12_14_000000_add_included_in_item_id_to_quote_items'
  UNION ALL SELECT '2026_12_14_000100_add_show_item_quantities_to_quotes_table'
  UNION ALL SELECT '2026_12_14_000200_create_task_activities_table'
) m
WHERE NOT EXISTS (
  SELECT 1 FROM `migrations` x WHERE x.`migration` = m.`name`
);

-- Comprobación: debe devolver 6.
SELECT COUNT(*) AS `migraciones_registradas`
FROM `migrations`
WHERE `migration` IN (
  '2026_12_13_000000_add_currency_to_quotes_table',
  '2026_12_13_000100_create_bank_accounts_table',
  '2026_12_13_000200_add_bank_account_id_to_quotes_table',
  '2026_12_14_000000_add_included_in_item_id_to_quote_items',
  '2026_12_14_000100_add_show_item_quantities_to_quotes_table',
  '2026_12_14_000200_create_task_activities_table'
);
