# Plan F2 · Automatizaciones y eficiencias por módulo

> Estado: propuesta revisada contra el código actual. Lo marcado ✅ ya está
> implementado en esta rama.

## Cómo leerlo

- **Prioridad:** P1 = riesgo de dinero o de datos · P2 = tiempo del equipo ·
  P3 = higiene y mantenimiento.
- **Esfuerzo:** S ≤ 2 h · M ≤ 1 día · L > 1 día.
- **Riesgo:** probabilidad de romper algo que hoy funciona (bajo/medio/alto).

## Resumen

| ID | Módulo | Automatización | Prioridad | Esfuerzo | Riesgo |
| --- | --- | --- | --- | --- | --- |
| F2-1 | Auditoría | `activity:prune` mensual (retención 12 meses) | P3 | S | bajo ✅ |
| F2-2 | Hostings | Cifrar `support_password` y `support_credentials` | P1 | M | medio ✅ |
| F2-3 | Hostings | Aviso diario de renovaciones y vencidos | P1 | S | bajo ✅ |
| F2-4 | Cotizaciones | Aviso de propuestas vencidas / sin seguimiento | P1 | S | bajo ✅ |
| F2-5 | Proyectos y tareas | Resumen semanal: horas vs presupuesto y tareas vencidas | P2 | M | bajo |
| F2-6 | TPSP | Aviso de stock bajo y de kits sin componentes | P2 | M | bajo |
| F2-7 | Tiempos | Cerrar sesiones de pomodoro huérfanas | P2 | S | bajo |
| F2-8 | Auditoría | Auditar hostings, inventario y sitio público | P2 | S | bajo ✅ |
| F2-9 | Sitio público | `visits:prune` (retención 24 meses) | P3 | S | bajo |
| F2-10 | Dinero | Pruebas de `ClientController`, `QuoteController`, pagos y `QuoteBalanceService` | P1 | L | bajo ✅ |
| F2-11 | Plataforma | Normalizar Pint en `lang/`, `database/seeders`, `resources/` | P3 | M | bajo |
| F2-12 | Plataforma | Índices y consultas lentas (búsquedas con `LIKE`, dashboard) | P2 | M | bajo |
| F2-13 | Cotizaciones | Conceptos, total aceptado y link público de aceptación (WhatsApp) | P1 | L | medio ✅ |

## F2-1 · Retención de la bitácora ✅

`activity_logs` gana una fila por cada alta, edición o borrado. Crecimiento
lento pero infinito, sin comando de limpieza.

- **Hecho:** `php artisan activity:prune {--days=365} {--dry-run}`, con piso de
  seguridad de 30 días y borrado por bloques de 1 000. Programado el día 1 de
  cada mes a las 05:30 (`routes/console.php`).
- **Pruebas:** `tests/Feature/ActivityLogPruneTest.php` (retención, dry-run,
  piso mínimo, retención personalizada).

## F2-2 · Hostings: credenciales cifradas ✅

`hosting_clients.support_credentials` (usuario/contraseña de cada panel) y la
columna vieja `support_password` se guardaban en texto plano: cualquiera con
acceso a MySQL o a un respaldo los leía.

- **Hecho:** cast `encrypted:array` / `encrypted` en `HostingClient`: escribir
  cifra, leer descifra, y el formulario no cambió.
- **Migración** `2026_11_28_000000_encrypt_hosting_credentials`: las dos columnas
  pasan a `TEXT` (el sobre cifrado no cabe en `VARCHAR(255)` y no es JSON válido)
  y re-cifra lo existente llamando al comando, para no duplicar la lógica.
- **Comando** `hosting:encrypt-credentials {--dry-run}`: una sola pasada,
  idempotente (reconoce lo ya cifrado intentando descifrarlo), por bloques de
  200 y sin mover `updated_at`. Se puede volver a correr tras restaurar un
  respaldo anterior al cambio.
- **Front:** el listado (`/hosting-clients`) dejó de mandar credenciales al
  navegador; sólo la ficha y el formulario de edición las reciben.
  `support_password` quedó en `$hidden`.
- **Arreglo de paso:** `store()` filtraba credenciales vacías sin `array_values`.
  Si el primer renglón iba vacío, el JSON se guardaba como objeto y la pantalla
  de la ficha no pintaba las contraseñas.
- **Pruebas:** `tests/Feature/HostingCredentialEncryptionTest.php` (8): ida y
  vuelta por el formulario, formulario de edición descifrado, listado sin
  credenciales, columnas `TEXT`, conversión de lo viejo, doble pasada sin
  doble-cifrado, `--dry-run` y renglón vacío.
- **Ojo (ver `docs/operacion.md`):** la llave es `APP_KEY`; si se pierde o se
  cambia, esas contraseñas quedan ilegibles y no hay forma de recuperarlas. Al
  desplegar hay que correr `php artisan migrate --force` en la misma ventana que
  el código: con el código nuevo y la migración pendiente, la pantalla de
  hostings falla al descifrar texto plano.

## F2-3 · Hostings: renovaciones (P1) ✅

`next_payment_date` solo avanza cuando alguien registra un pago
(`HostingClientController@storePayment`); nadie revisaba qué estaba por vencer.

- **Hecho:** `hosting:renewals [--days=N] [--dry-run]`, diario a las 08:00 → un
  solo correo (`HostingRenewalsDigest`) con los servicios que ya vencieron y los
  que vencen en la ventana, más los contadores «vencidos / por vencer» en la
  tarjeta de hostings del dashboard.
- **Alcance:** solo servicios `Interno` y `Activo` con `next_payment_date`; los
  externos no se cobran y los suspendidos ya se decidieron. La ventana vive en
  `config/ops.php → hosting_renewals_days` (7 días) y el dashboard lee la misma
  llave, para que el panel y el correo no digan cosas distintas.
- **No hace:** cambiar `status` a `Suspendido`. Suspender el hosting de un
  cliente es una decisión comercial, no un cron.
- **Pruebas:** `tests/Feature/HostingRenewalsTest.php` (8): vencido + por vencer,
  nada que avisar, externos/suspendidos/cancelados ignorados, `--dry-run`,
  ventana por `--days`, ventana por configuración, render del correo y
  contadores del dashboard.

## F2-4 · Cotizaciones: seguimiento (P1) ✅

`quotes.valid_until` existía, pero nada lo vigilaba: una propuesta enviada podía
quedar vencida durante semanas sin que nadie la retomara.

- **Hecho:** `quotes:follow-up [--days=N] [--dry-run]`, diario a las 08:10 → un
  solo correo (`QuoteFollowUpDigest`) con (a) cotizaciones en estado `Enviado`
  cuya `valid_until` ya pasó y (b) `Enviado` sin movimiento en más de 15 días
  (se mide con `sent_at`; si falta, `updated_at`). La que cae en los dos
  criterios se reporta una sola vez, como vencida.
- **Ventana:** `config/ops.php → quote_follow_up_days` (15 días).
- **No hace:** inventar un estado `Vencida`. Los estados actuales
  (`Pendiente`, `Enviado`, `Aceptado`, `Rechazado`, `Pagado`) están cableados en
  `QuoteController@updateStatus` y en `Quote/Index.vue`; agregar uno toca
  ambos lados y el flujo de pagos. El aviso por correo resuelve el 90 % del
  problema sin ese riesgo.
- **Pruebas:** `tests/Feature/QuoteFollowUpTest.php` (8): vencida, sin
  seguimiento, sin doble conteo, estados ya cerrados, `--dry-run`, ventana por
  `--days`, ventana por configuración y render del correo.

## F2-5 · Proyectos y tareas (P2)

`projects.budgeted_hours` y `quotes.budgeted_hours` existen y `time_logs`
acumula horas reales, pero nadie compara ambos; `tasks.due_date` tampoco se
vigila.

- **Propuesta:** `team:weekly-digest` los lunes 07:30 → un correo por persona
  con: proyectos donde las horas consumidas pasan el 80 % del presupuesto,
  tareas vencidas y tareas que vencen esta semana.
- **Por qué semanal y no diario:** un correo diario con la misma lista se ignora
  en dos semanas.

## F2-6 · TPSP: inventario (P2)

`tpsp_products.stock` se mueve con `tpsp_inventory_movements`, pero no hay
mínimo por producto ni cálculo de disponibilidad de kits
(`tpsp_kit_components` guarda cuánto consume cada componente).

- **Propuesta:** campo `min_stock` por producto (nullable, editable en el
  formulario) + comando `tpsp:stock-alerts` diario que reporte: productos bajo
  mínimo, kits cuya disponibilidad real es menor a 1 y órdenes de producción con
  `due_date` en los próximos 3 días.
- **Dependencia:** el equipo debe definir el mínimo por producto; sin ese dato el
  aviso solo sirve para `stock = 0`.

## F2-7 · Tiempos y pomodoro (P2)

Una sesión de pomodoro que se inicia y nunca se detiene queda abierta para
siempre y ensucia los reportes de horas.

- **Propuesta:** `pomodoro:close-stale --hours=12` diario a las 00:30 → cierra
  sesiones sin `end_time` recortándolas a `start_time + duración configurada` y
  deja nota en el log. Nunca borra.

## F2-8 · Auditoría: cobertura ✅

Se auditaban `Client`, `Quote`, `ClientPayment`, `Project`, `Task` y `User`.
Quedaban fuera tres áreas donde un cambio silencioso duele:

- `HostingClient` / `HostingPayment` (dinero recurrente y credenciales),
- `tpspInventoryMovement` (inventario y costos),
- `Event` / `EventRegistration` / `WebContent` (contenido público).

- **Hecho:** los seis modelos entraron a `AppServiceProvider::AUDITED_MODELS` y
  `ActivityLog::labelFor()` les dio etiqueta (`Hosting`, `Pago de hosting`,
  `Inventario`, `Evento`, `Registro a evento`, `Contenido web`). El panel
  `/admin/audit` los filtra con sus propias claves (`hosting`,
  `hosting_payment`, `inventory`, `event`, `event_registration`,
  `web_content`).
- **Credenciales:** `AuditObserver` ahora separa dos listas.
  `SECRET_ATTRIBUTES` (`password`, `support_credentials`, `support_password`,
  `two_factor_*`) registra **que** cambió el campo, con el valor sustituido por
  `••••`; antes, un cambio de contraseña no dejaba ningún rastro.
  `IGNORED_ATTRIBUTES` (`last_login_at`, `remember_token`, timestamps y la
  `ip_address` / `user_agent` del propio registro) no escribe nada: iniciar
  sesión no ensucia la bitácora y la fila no repite la IP que ya guarda.
- **Detalle legible:** el resumen ya no depende sólo de `name`; usa el título en
  español del contenido, el proveedor del hosting, el monto del pago de hosting
  y el `tipo ×cantidad` del movimiento de inventario.
- **Bug encontrado:** el panel cargaba `user:id,name,profile_photo_url`, pero
  `profile_photo_url` es un accessor, no una columna. SQLite no se quejaba
  (interpreta el identificador entre comillas como texto), MySQL sí: cualquier
  fila con usuario tumbaba `/admin/audit` con un 500. Ahora se selecciona
  `profile_photo_path` y el accessor arma la URL.
- **Pruebas:** `tests/Feature/AuditCoverageTest.php` (10): alta de hosting sin
  credenciales, antes/después del monto, pago de hosting con monto, movimiento
  de inventario, publicar evento, registro público sin usuario, contenido web,
  rotación de credenciales redactada, login que no escribe y filtros del panel.
- **Fuera por ahora:** `tpspProduct`, `tpspKitComponent` y `EventWinner`. El
  catálogo de productos queda cubierto en la práctica por sus movimientos de
  inventario; agregarlos es una línea más en la lista si el equipo lo pide.

## F2-9 · Visitas del sitio (P3)

`page_visits` es la tabla que más crece (una fila por visita, con user-agent y
referrer). Las métricas del panel solo usan 12 meses.

- **Propuesta:** `visits:prune --months=24` mensual, con `--dry-run`.

## F2-10 · Pruebas del dinero ✅

`ClientController` (saldos), `QuoteController` (transiciones de estado y pagos),
`ClientPaymentController` y `QuoteBalanceService` no tenían pruebas propias. Es
el punto donde un cambio “inocente” rompe una factura.

- **Hecho:** 30 pruebas nuevas en cuatro archivos, todos en `tests/Feature`:
  - `QuoteBalanceTest.php`: saldo contra `final_amount` (no contra `amount`),
    pagos parciales y totales, reversión a `Aceptado` al borrar el pago que
    cubría el total, retención ISR, descuento antes de IVA, cotización
    `Rechazado` que no se marca pagada, prospecto que se vuelve cliente al
    cobrar y pago sin cotización.
  - `ClientPaymentTest.php`: alta con y sin comprobante, monto en cero
    rechazado, edición y borrado que recalculan la cotización, y operador que
    registra pero no edita ni borra.
  - `QuoteMoneyTest.php`: retención RESICO al crear (persona moral con factura
    → 1.25 %; persona física o sin factura → 0), `amount_usd`, transiciones
    permitidas con sus fechas, borrado bloqueado en `Pagado` y borrado de una
    cotización `Pendiente` que desliga sus pagos sin perder el dinero, y marcar
    `Pagado` a mano que no crea pagos ni mueve el saldo.
  - `ClientMoneyTest.php`: facturado vs cobrado en el panel y en la ficha.
- **Dos bugs de dinero que las pruebas destaparon y ya están corregidos:**
  - `ClientController@index` no seleccionaba `needs_invoice`, `isr_retention`
    ni `aplica_retencion` al cargar las cotizaciones del modal de pagos, así
    que `final_amount` se calculaba sin IVA ni retención y el saldo mostrado
    era mayor al real.
  - La fórmula `amount * (1 - descuento / 100)` hacía **división entera** en
    SQLite (`10 / 100 = 0`), en `ClientController` y `DashboardController`; en
    MySQL funcionaba por casualidad. Ahora usa `/ 100.0` y da lo mismo en las
    dos bases, que es justo lo que permite probar el dinero en SQLite.
- **Pendiente de decisión:** `quotes.client_id` es `RESTRICT`, así que borrar un
  cliente con cotizaciones termina en error 500. Opciones: bloquear el borrado
  con un mensaje claro (recomendado: conserva el historial) o `cascade` (borra
  cotizaciones y, con ellas, el historial de pagos del cliente).

## F2-11 · Pint del árbol legacy (P3)

`lang/`, `database/seeders` y `resources/` todavía no pasan Pint y están fuera
del job de CI. Son la mayor parte de los archivos del repo.

- **Propuesta:** una rama con **solo** el reformateo (`pint lang database/seeders
  resources`) y sin cambios funcionales, para que el diff se pueda revisar de un
  vistazo; después se suman las rutas al workflow.
- **Riesgo:** bajo en PHP; en `resources/` solo hay Blade/Vue, que Pint ni toca
  (se puede validar con `prettier` más adelante, sin bloquear el CI).

## F2-12 · Índices y consultas (P2)

Puntos revisados que van a doler cuando la base crezca:

- Búsquedas `LIKE '%texto%'` sobre `clients.name/email` y `quotes` (full scan;
  aceptable hoy, a vigilar con >20 000 filas). Si crece, índice `FULLTEXT` en
  MySQL o búsqueda por prefijo.
- `Quote/Index` y `Client/Index` cargan relaciones por fila: revisar `with()` en
  los controladores antes de paginar más de 25.
- `activity_logs` ya tiene índices por `created_at` y `(auditable_type,
  auditable_id)`; si se agrega el filtro por acción en el panel conviene
  `(action, created_at)`.
- `page_visits` ya tiene índices por `visited_at`, `path` y `device`; el reporte
  por rango de fechas los usa bien.

## F2-13 · Cotizaciones: conceptos y aceptación en línea ✅

La cotización era un documento de un solo monto con descripción libre: el
cliente no podía decir "esto sí, esto no" y, cuando lo decía por WhatsApp, el
equipo recalculaba a mano lo que se cobraba.

- **Hecho:** `quote_items` (nombre, descripción, cantidad, precio unitario,
  `is_required`, `is_selected`, `sort_order`). El monto se calcula de los
  conceptos con precio; un concepto sin precio se muestra como *incluido* y no
  suma. `quotes.accepted_subtotal` guarda lo que el cliente aceptó.
- **Total cotizado vs total aceptado:** `amount` sigue siendo todo lo cotizado;
  saldo, IVA, retención y dashboard se calculan sobre `accepted_subtotal` (o
  `amount` si nadie ha aceptado). `QuoteTotalsService` centraliza la
  aritmética y `Quote::contractBase()` la expone al resto del sistema.
- **Link público (solo WhatsApp):** `quotes.public_token` con URL
  `/cotizacion/{token}`. El cliente ve el documento, marca los servicios que
  quiere, acepta o rechaza con motivo y comenta. No hay correo ni cuenta.
- **Trazabilidad:** `viewed_at` y `views_count`; la primera visita pasa la
  cotización de `Pendiente` a `Enviado` con `sent_at`. `quote_responses` guarda
  aceptaciones (con `items_snapshot`), rechazos y comentarios del cliente, más
  las respuestas del equipo desde el panel.
- **Sin congelar:** editar una cotización aceptada recalcula el total aceptado
  con los conceptos marcados y lo avisa en el mensaje de guardado. El admin
  puede seguir aceptando a mano (`updateStatus`), que fija el mismo
  `accepted_subtotal`.
- **Pruebas:** `tests/Feature/QuoteItemsTest.php` y `PublicQuoteTest.php` (18
  pruebas), además del resto de la suite del dinero.
- **Límite conocido:** `Pagado` sigue sin editarse (el botón queda
  deshabilitado y `QuoteController@edit/update` lo rechaza); para corregir un
  monto cobrado hay que revertir a `Aceptado` primero.



| Tema | Opciones | Afecta a |
| --- | --- | --- |
| ¿Quién recibe los avisos? | `DTW_OPS_EMAIL` (hoy; F2-3 y F2-4 ya lo usan) vs correo de dirección + copia a operación | F2-5, F2-6 |
| Retención de la bitácora | 12 meses (propuesto) vs 24 vs permanente | F2-1 |
| Retención de visitas | 24 meses (propuesto) vs 36 vs agregados mensuales | F2-9 |
| Mínimo de stock por producto | lo define el equipo en el formulario vs valor global en `.env` | F2-6 |
| Cifrado de credenciales | ✅ cifrado en la app con `APP_KEY` (F2-2); el gestor de contraseñas externo sigue abierto como paso siguiente | F2-2 |
| Borrar un cliente con cotizaciones | bloquear con mensaje claro (propuesto) vs `cascade` sobre las cotizaciones | F2-10 |

## Orden sugerido de ejecución

1. ~~**F2-10** (pruebas del dinero)~~ ✅, ~~**F2-2** (credenciales)~~ ✅ y
   ~~**F2-3** / **F2-4** (avisos diarios)~~ ✅: los riesgos de dinero y los
   puntos ciegos de hostings y cotizaciones quedaron cerrados.
2. ~~**F2-8** (cobertura de auditoría)~~ ✅: hostings, inventario y contenido
   público ya quedan en la bitácora, con las credenciales redactadas.
3. **F2-5**, **F2-6**, **F2-7**, **F2-9**: automatizaciones de operación.
4. **F2-11** y **F2-12**: higiene y rendimiento, sin prisa.

## Reglas de oro para cualquier automatización nueva

- **Nunca** mover dinero, borrar pagos ni cambiar estados de negocio
  (`Pagado`, `Aceptado`, `Suspendido`) desde un cron: solo avisar y dejar la
  decisión a una persona.
- Todo comando nuevo: `--dry-run`, `withoutOverlapping()` y salida legible en
  español (es lo que se ve en `schedule:list` y en los logs).
- Un correo agrupado vale más que diez alertas; si el aviso se repite sin
  cambios, la gente deja de leerlo.
- Cada comando entra con su prueba en `tests/Feature` y aparece en la tabla de
  `docs/operacion.md`.



