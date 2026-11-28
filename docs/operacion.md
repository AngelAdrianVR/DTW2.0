# Operación de DTW 2.0

Guía corta para dejar el sistema corriendo de forma segura en el servidor:
cuentas y roles, tareas programadas, worker de colas, respaldos, monitoreo,
bitácora de auditoría e integración continua.

## 1. Cron del scheduler

Todo lo programado vive en `routes/console.php` y depende de una sola entrada
de cron en el servidor:

```cron
* * * * * cd /ruta/al/proyecto && php artisan schedule:run >> /dev/null 2>&1
```

Tareas programadas actuales (`php artisan schedule:list`):

| Cuándo | Comando | Para qué |
| --- | --- | --- |
| 01:00 diario | `content:unpublish-expired` | Despublica contenido web vencido |
| 03:00 diario | `db:backup` | Respaldo de la base de datos |
| 04:30 domingos | `db:backup --include-storage` | Respaldo de base + archivos públicos |
| cada hora (:15) | `ops:health` | Revisa colas, respaldos y scheduler |
| 05:00 lunes | `queue:prune-failed --hours=336` | Limpia jobs fallidos de más de 14 días |
| cada 5 min | `ops-heartbeat` | Latido que `ops:health` usa para detectar un cron caído |

## 2. Worker de colas

Los correos (leads, registros a eventos, alertas) y cualquier job de la cola
`database` necesitan un worker vivo:

```bash
php artisan queue:work --tries=3 --timeout=90
```

En producción conviene supervisarlo con systemd/supervisor con reinicio
automático. Si el worker muere, `ops:health` lo detecta por los jobs que se
quedan atorados más de 30 minutos.

## 3. Respaldos

```bash
php artisan db:backup                     # base de datos
php artisan db:backup --include-storage   # base + archivos de storage/app/public
php artisan db:backup --dry-run           # solo muestra la configuración
php artisan db:backup --keep=60 --keep-monthly=12
```

- Los archivos quedan en `storage/app/private/backups` (disco `local`, no
  accesible desde la web) con el formato `db-<conexión>-AAAA-MM-DD_HHMMSS.sql.gz`.
- Se conservan los últimos `BACKUP_KEEP_DAYS` días (30 por defecto) y la copia
  más reciente de los últimos `BACKUP_KEEP_MONTHLY` meses (6 por defecto).
- Si `mysqldump` está instalado se usa automáticamente (más rápido); si no, el
  volcado se hace por PDO, que funciona en hosting compartido sin binarios.
- Cada respaldo se verifica antes de darse por bueno: si el archivo no contiene
  estructuras de tablas se descarta y se manda un correo de alerta.
- **Copia los respaldos fuera del servidor** (rsync, S3, Drive). Un respaldo que
  vive en el mismo disco que la base no protege ante la pérdida del servidor.

### Restaurar

MySQL/MariaDB:

```bash
gunzip -c storage/app/private/backups/db-mysql-AAAA-MM-DD_HHMMSS.sql.gz \
  | mysql -u usuario -p nombre_base
```

SQLite:

```bash
gunzip -c storage/app/private/backups/db-sqlite-AAAAMMDD_HHMMSS.sql.gz > base.sqlite
```

El volcado incluye `DROP TABLE IF EXISTS` + `CREATE TABLE` + `INSERT`, así que
restaura sobre una base existente sin pasos previos.

## 4. Monitoreo (`ops:health`)

```bash
php artisan ops:health            # revisa y avisa por correo si algo falla
php artisan ops:health --no-mail  # solo consola
```

Chequeos:

| Chequeo | Alerta cuando |
| --- | --- |
| Jobs fallidos | Hay jobs en `failed_jobs` en las últimas 24 h |
| Cola pendiente | Más de 100 jobs o el más antiguo lleva +30 min esperando |
| Respaldo reciente | No hay respaldos o el último tiene más de 36 h |
| Scheduler | El latido (`ops:last_run`) tiene más de 15 min o no existe |

Los umbrales se ajustan en `config/ops.php` y el destinatario con
`DTW_OPS_EMAIL`.

## 5. Variables de entorno relevantes

```dotenv
DTW_LEAD_EMAIL=contacto@dtw.com.mx   # leads del formulario
DTW_OPS_EMAIL=contacto@dtw.com.mx    # alertas de operación
BACKUP_DISK=local
BACKUP_PATH=backups
BACKUP_KEEP_DAYS=30
BACKUP_KEEP_MONTHLY=6
MYSQLDUMP_PATH=                      # vacío = volcado por PDO
BACKUP_NOTIFY_EMAIL=contacto@dtw.com.mx
```

Requiere `QUEUE_CONNECTION=database` (o redis) y un worker corriendo: si el
correo de alerta no se puede enviar, el fallo queda registrado en el log y el
mailable en `failed_jobs`.

## 6. Cuentas y roles

| Rol | Puede | No puede |
| --- | --- | --- |
| `admin` | Todo | — |
| `operador` | Clientes, cotizaciones, proyectos, tareas, registrar pagos, hostings, pomodoro | Gestionar usuarios, entrar a `/admin` (sitio público, eventos, métricas, auditoría), **borrar** clientes/cotizaciones/proyectos/pagos, **editar o borrar** pagos ya registrados |

- El **registro público está cerrado** (`config/fortify.php`): las cuentas se
  crean desde *Usuarios → Crear Usuario*.
- Los usuarios que ya existían quedaron como `admin` en la migración
  `2026_11_27_000000_add_role_to_users_table`; a partir de ahí, cada alta
  elige rol de forma explícita (por defecto `operador`).
- Alta de una persona nueva: *Usuarios → Crear Usuario* con rol `Operador`,
  contraseña temporal y pedirle que la cambie en *Mi Perfil*.
- El **último administrador** no puede quitarse el rol ni eliminarse: el
  sistema lo impide en `UserController` para no quedarse sin acceso.
- El rol se aplica en dos capas: middleware `admin`
  (`App\Http\Middleware\EnsureUserIsAdmin`) en `/users` y `/admin`, y policies
  (`app/Policies`) invocadas con `$this->authorize()` en los controladores.
  Ocultar el menú en el frontend es solo cosmético: el backend siempre valida.
- **Al desplegar:** `php artisan migrate` agrega `users.role` (deja a todos los
  usuarios actuales como `admin`) y crea `activity_logs`. Sin ese paso la
  gestión de usuarios y la auditoría fallan.

## 7. Bitácora de auditoría

Cada alta, edición o borrado de `Client`, `Quote`, `ClientPayment`, `Project`,
`Task` y `User` se guarda en la tabla `activity_logs` con: usuario, acción,
modelo afectado, IP, user-agent y el detalle `campo: antes → después`.
**Las contraseñas, tokens y secretos 2FA nunca se guardan.**

- Se consulta en `/admin/audit` (solo administradores), con filtros por módulo,
  acción, usuario y búsqueda por detalle o IP.
- Se registra automáticamente con `App\Observers\AuditObserver`, dado de alta en
  `AppServiceProvider::AUDITED_MODELS`; para auditar otro modelo basta agregarlo
  a esa lista y a `ActivityLog::labelFor()`.
- La tabla no se poda sola. Con el volumen actual (una fila por cambio) tarda
  años en crecer; si algún día molesta, conviene un comando `activity:prune`
  que borre registros de más de N meses.

## 8. Integración continua

`.github/workflows/ci.yml` corre en cada `push`, `pull_request` y a mano:

| Job | Qué valida |
| --- | --- |
| Estilo (Pint) | `vendor/bin/pint --test` sobre `app config routes database/migrations database/factories tests bootstrap/app.php` |
| Frontend | `npm ci` + `npm run build` (Vite) |
| Pruebas (sqlite) | `php artisan test` con la configuración de `phpunit.xml` |
| Pruebas (mysql) | `vendor/bin/phpunit --configuration=phpunit.mysql.xml` contra MySQL 8 |

Notas:

- El árbol legacy (`lang/`, `database/seeders`, `resources/`) todavía no pasa
  Pint; quedó fuera del job para no mezclar un reformateo masivo con cambios
  funcionales. Se normaliza en F2.
- En local, la suite de MySQL necesita una base `dtw2_test` y credenciales en
  `phpunit.mysql.xml` (o en el entorno, que tiene prioridad).
- Se usa `vendor/bin/phpunit` para el job de MySQL porque
  `artisan test --configuration=...` devuelve código 1 aunque todo pase.

