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

];
