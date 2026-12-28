-- =============================================================================
-- DTW 2.0 · Limpieza de avisos «Abrieron tu cotización» (phpMyAdmin)
-- -----------------------------------------------------------------------------
-- Equivale a la migración 2026_12_27_000000_delete_legacy_viewed_quote_notifications.
--
-- La campana ya no avisa cuando alguien abre el link público de una cotización
-- (el equipo también lo abre para revisar), pero los avisos viejos de tipo
-- `viewed` seguían guardados y aparecían en la campana.
--
-- · Sólo borra las notificaciones de tipo `viewed`; los avisos de aceptar,
--   rechazar y comentar quedan intactos.
-- · Es idempotente: si ya no hay ninguna, borra 0 filas. Se puede correr varias
--   veces.
-- · Pega el archivo en phpMyAdmin -> pestaña SQL -> Continuar.
-- =============================================================================

SET NAMES utf8mb4;

DELETE FROM `notifications`
WHERE JSON_UNQUOTE(JSON_EXTRACT(`data`, '$.kind')) = 'viewed';
