<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Monitoreo de operación (comando ops:health)
    |--------------------------------------------------------------------------
    |
    | Umbrales con los que `ops:health` decide si algo requiere atención. Se
    | ejecuta cada hora desde el scheduler y manda un correo a `email` cuando
    | algún chequeo falla.
    |
    */

    'email' => env('DTW_OPS_EMAIL', env('DTW_LEAD_EMAIL', 'contacto@dtw.com.mx')),

    // Jobs que fallaron en las últimas N horas antes de alertar.
    'failed_jobs_window_hours' => 24,
    'failed_jobs_threshold' => 0,

    // Jobs esperando en la cola: se alerta si hay más de N o si el más viejo
    // lleva más de N minutos esperando (señal de que el worker no corre).
    'jobs_backlog_threshold' => 100,
    'jobs_max_age_minutes' => 30,

    // Antigüedad máxima aceptable del respaldo más reciente.
    'backup_max_age_hours' => 36,

    // Antigüedad máxima aceptable del latido del scheduler.
    'heartbeat_max_age_minutes' => 15,
    'heartbeat_cache_key' => 'ops:last_run',

    /*
    |--------------------------------------------------------------------------
    | Avisos de negocio (F2-3 / F2-4)
    |--------------------------------------------------------------------------
    |
    | Ventanas de los correos diarios. Los dos avisos se mandan al mismo buzón
    | (`email` arriba) y también se pueden ajustar por comando con `--days`.
    | El contador de hostings del dashboard usa la misma ventana, para que el
    | panel y el correo no digan cosas distintas. Las renovaciones de hosting
    | además dejan aviso en la campana del panel (una sola vez por hosting y
    | por vencimiento, no cada mañana).
    |
    */

    // Días hacia adelante que cuentan como "renovación por vencer".
    'hosting_renewals_days' => 7,

    // Días en estado `Enviado` sin movimiento para considerarla abandonada.
    'quote_follow_up_days' => 15,

];
