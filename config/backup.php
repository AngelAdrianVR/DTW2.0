<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Respaldo de la base de datos
    |--------------------------------------------------------------------------
    |
    | `db:backup` escribe un volcado comprimido en el disco indicado. Por
    | defecto usa el disco `local` (storage/app/private) para que el archivo
    | nunca quede accesible desde la web.
    |
    | Si `mysqldump` está instalado, se usa (más rápido y probado en
    | producción). Si no, el comando hace el volcado por PDO: funciona igual
    | para MySQL y SQLite, aunque consume más memoria en tablas enormes.
    |
    */

    'disk' => env('BACKUP_DISK', 'local'),

    'path' => env('BACKUP_PATH', 'backups'),

    // Días que se conserva cada respaldo diario.
    'keep_days' => (int) env('BACKUP_KEEP_DAYS', 30),

    // Copias mensuales extra que se conservan aunque superen `keep_days`.
    'keep_monthly' => (int) env('BACKUP_KEEP_MONTHLY', 6),

    // Ruta al binario de mysqldump. Déjalo vacío para usar el volcado por PDO.
    'mysqldump' => env('MYSQLDUMP_PATH'),

    // Correo que recibe el aviso cuando un respaldo falla.
    'notify_email' => env('BACKUP_NOTIFY_EMAIL', env('DTW_OPS_EMAIL', 'contacto@dtw.com.mx')),

];
