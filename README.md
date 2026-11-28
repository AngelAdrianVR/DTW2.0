# DTW 2.0

Sistema de gestión de la agencia: CRM de clientes y cotizaciones, pagos y saldos,
proyectos y tareas con cronómetro, producción e inventario (TPSP), hostings,
sitio público con eventos, y back-office del contenido web.

- **Stack:** Laravel 12 · Jetstream/Fortify · Inertia + Vue 3 · PrimeVue · Tailwind · MySQL · Sanctum · spatie/laravel-medialibrary
- **Operación (cron, colas, respaldos, monitoreo, roles, auditoría, CI):** ver [docs/operacion.md](docs/operacion.md)
- **Plan de automatizaciones por módulo:** ver [docs/plan-f2.md](docs/plan-f2.md)


## Requisitos

- PHP 8.2+ con `pdo_mysql`, `mbstring`, `zip`, `gd`
- Composer y Node 20+
- MySQL 8 (o MariaDB 10.6+)

## Instalación local

```bash
composer install
cp .env.example .env
php artisan key:generate
npm install
php artisan migrate --seed
npm run build
composer dev     # servidor + worker de colas + logs + vite
```

## Comandos útiles

```bash
php artisan test                                   # suite completa (SQLite en memoria)
vendor/bin/phpunit --configuration=phpunit.mysql.xml   # suite contra MySQL (base dtw2_test)
vendor/bin/pint                                    # estilo de código
php artisan db:backup                              # respaldo comprimido de la base
php artisan ops:health                             # revisa colas, respaldos y scheduler
php artisan activity:prune --dry-run               # retención de la bitácora (12 meses)
php artisan hosting:encrypt-credentials --dry-run  # cifra credenciales de hosting en claro
php artisan hosting:renewals --dry-run             # hostings vencidos y por vencer
php artisan quotes:follow-up --dry-run             # cotizaciones vencidas o sin seguimiento

php artisan schedule:list                          # tareas programadas
```

## Roles

| Rol | Alcance |
| --- | --- |
| `admin` | Todo: usuarios, sitio público, montos, borrados, auditoría |
| `operador` | Día a día: clientes, cotizaciones, proyectos, tareas, registrar pagos |

El registro público está cerrado: las cuentas se crean desde *Usuarios* y cada
alta elige el rol. Los cambios sensibles quedan en la bitácora (`/admin/audit`).

## Antes de publicar en el servidor

1. Cron del scheduler: `* * * * * cd /ruta && php artisan schedule:run >> /dev/null 2>&1`
2. Worker de colas supervisado: `php artisan queue:work --tries=3 --timeout=90`
3. `DTW_OPS_EMAIL` y variables `BACKUP_*` reales en `.env`
4. Copiar los respaldos fuera del servidor
5. Correr `php artisan migrate --force` junto con cada despliegue y **guardar
   `APP_KEY`** fuera del servidor: las credenciales de hosting están cifradas con
   ella y sin la llave no se pueden leer.

Detalle de cada punto en [docs/operacion.md](docs/operacion.md).
