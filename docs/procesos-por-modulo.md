# Procesos por módulo de DTW 2.0

Documento de referencia **funcional** de cada módulo del sistema: quién
interviene, qué pasos se siguen hoy, qué entidades y estados existen, qué está
automatizado y qué sigue siendo trabajo manual.

Su objetivo es servir de base para decidir **qué automatizar primero**. Todo lo
descrito se obtuvo leyendo el código (rutas, controladores, modelos, observers,
comandos y scheduler), no de suposiciones. Cuando algo no existe en el código se
marca explícitamente como hueco.

- Documento complementario: [`operacion.md`](./operacion.md) (cron, worker,
  respaldos, monitoreo, roles, auditoría, CI). Aquí no se repite esa operación:
  se enlaza cuando aplica.
- Fecha de levantamiento: **28 de noviembre de 2026**.
- Alcance: `routes/web.php`, `routes/console.php`, `app/Http/Controllers`,
  `app/Http/Middleware`, `app/Models`, `app/Observers`, `app/Services`,
  `app/Console/Commands`, `app/Providers/AppServiceProvider.php` y
  `resources/js/Layouts/AppLayout.vue`.
- Fuera de alcance: detalle de componentes Vue (se citan solo para ubicar la
  pantalla), configuración de servidor y contenidos legales.

## Leyenda

| Marca | Significado |
| --- | --- |
| 🤖 | Automatización **en código** (observer, hook de modelo, servicio, middleware). |
| ⏱️ | Automatización **programada** (`routes/console.php` + cron). |
| 👤 | Paso **manual** que hoy hace una persona. |
| ⚠️ | **Hueco** o riesgo detectado: no hay automatización y conviene evaluarla. |

Roles: `admin` y `operador` (ver `operacion.md` §6). El menú lateral
(`resources/js/Layouts/AppLayout.vue`) agrupa: Dashboard, CRM (Clientes,
Cotizaciones), PMS (Proyectos), Usuarios, Hostings, Recursos Web, Eventos,
Métricas de Visitas y TPSP. La bitácora de auditoría sigue disponible para
`admin` en `/admin/audit`, pero ya no tiene entrada en el menú.

---

## 0. Piezas transversales (aplican a todos los módulos)

Si se cambia alguna de estas piezas, cambia el comportamiento de varios módulos.

### 0.1 Registro de observers y listeners

`app/Providers/AppServiceProvider.php` concentra el cableado:

| Disparador | Efecto | Archivo |
| --- | --- | --- |
| `Login` (Fortify) | Guarda `users.last_login_at` | `AppServiceProvider::boot()` |
| `Task` creada/actualizada/borrada | Recalcula el estado del proyecto | `app/Observers/TaskObserver.php` |
| `ClientPayment` guardado/borrado | Sincroniza estado y fechas de la cotización | `app/Observers/ClientPaymentObserver.php` |
| `Client`, `ClientPayment`, `Project`, `Quote`, `Task`, `User` (alta/edición/borrado) | Escribe en `activity_logs` | `app/Observers/AuditObserver.php` |

`AUDITED_MODELS` es una lista cerrada: **lo que no está ahí no queda auditado**
(hoy faltan `HostingClient`, `HostingPayment`, `Event`, `EventRegistration`,
`EventWinner`, `WebContent`, `SiteSetting` y todo TPSP).

### 0.2 Servicio de saldo de cotizaciones

`app/Services/QuoteBalanceService.php` es la única fuente de verdad de "cuánto se
ha pagado" y "qué estado toca":

- `totalPaid()` = suma de `client_payments.amount` de la cotización.
- `balance()` = `final_amount` − pagado (puede ser negativo si pagaron de más).
- `isSettled()` = saldo ≤ `0.009` (tolerancia de redondeo).
- `syncStatus()`:
  - saldo cubierto y estado `Pendiente`/`Enviado`/`Aceptado` → **`Pagado`**, y
    completa `paid_at`/`accepted_at` con la fecha del último pago;
  - saldo pendiente y estado `Pagado` → **`Aceptado`** (revierte);
  - `Rechazado` nunca se sobreescribe: solo se registra un `Log::warning` para
    revisión manual.
- Al pasar a pagado promueve al cliente `Prospecto` → `Cliente`.

`final_amount` (accessor de `Quote`) = `amount` − descuento % + IVA si
`needs_invoice` − retención ISR si `aplica_retencion`. **Cualquier cálculo de
deuda que no use este accessor corre el riesgo de divergir** (ver §9 Dashboard).

### 0.3 Correos transaccionales

| Mailable | Se dispara en | Destinatario |
| --- | --- | --- |
| `LeadNotification` | `QuoteController::handleWebRequest` (formulario público) | `config('dtw.lead_email')` |
| `EventRegistrationNotification` | `EventRegistrationController::store` | `config('dtw.lead_email')` |
| `OpsAlert` | `ops:health` (monitoreo) | `DTW_OPS_EMAIL` |

Los tres implementan `ShouldQueue` y se envían con `Mail::send(...)`, por lo que
**quedan en la cola `database`**: sin worker vivo no salen (ver `operacion.md`
§2). Los envíos están envueltos en `try/catch` para que un fallo de SMTP no
rompa el alta del lead o del registro.

### 0.4 Scheduler

`routes/console.php` programa 7 tareas (tabla completa en `operacion.md` §1).
Para el análisis de automatización, las relevantes son:

| Tarea | Frecuencia | Módulo impactado |
| --- | --- | --- |
| `content:unpublish-expired` | diario 01:00 | Recursos Web / landing |
| `db:backup` (+ storage los domingos) | diario 03:00 / dom 04:30 | Operación |
| `ops:health` | cada hora :15 | Operación |
| `queue:prune-failed --hours=336` | lunes 05:00 | Operación |
| `activity:prune --days=365` | día 1, 05:30 | Auditoría |
| `ops-heartbeat` | cada 5 min | Operación |

### 0.5 Seguridad de acceso

- Rutas de negocio con `auth` (+ `verified` en cotizaciones); `/users` y
  `/admin` con middleware `admin`; el resto de acciones se autorizan con
  policies (`$this->authorize(...)`).
- Registro público cerrado (`config/fortify.php`): las cuentas se crean en
  *Usuarios → Crear Usuario*.
- El frontend oculta opciones con `page.props.auth.user.is_admin`, pero **el
  backend siempre valida**; ocultar el menú es solo cosmético.

---

## 1. Acceso, cuentas y seguridad (RRHH)

**Propósito.** Autenticar personas, asignar rol y mantener la trazabilidad de
quién puede qué.

**Actores.** `admin` (gestiona cuentas), cualquier usuario autenticado (perfil).

**Entidades.** `User` (`name`, `email`, `password`, `role`, `last_login_at`,
columnas 2FA), `ActivityLog` (auditoría de usuarios).

**Flujo actual**

1. 👤 Un `admin` entra a *Usuarios → Crear Usuario*, captura nombre, correo,
   contraseña (confirmada, `Rules\Password::defaults()`), rol
   (`admin`/`operador`) → `UserController::store`.
2. 🤖 El alta queda en `activity_logs` (`AuditObserver`).
3. 👤 El admin comunica la contraseña temporal **por fuera del sistema**.
4. 👤 La persona inicia sesión (Fortify) y, si hace falta, cambia su contraseña
   en *Mi Perfil*.
5. 🤖 En cada login, el listener de `Login` actualiza `last_login_at` (se usa en
   el KPI de desempeño del Dashboard).
6. 👤 `admin` edita nombre/correo/rol → `UserController::update`; el sistema
   impide quitar el rol al **último administrador**.
7. 👤 `admin` elimina cuentas → `destroy`; no puede borrarse a sí mismo ni al
   último administrador.

**Estados.** `role=admin|operador`. No hay estado "invitado/pendiente": la cuenta
nace utilizable.

**Qué está automatizado.** Auditoría de altas/ediciones/borrados; registro de
último acceso; bloqueo del último admin; rate limiting de Fortify en login y
reset.

**Qué sigue manual.** Crear la cuenta, definir y comunicar la contraseña
temporal, verificar que la persona la cambió, revocar accesos cuando alguien
sale de la empresa.

**Huecos y oportunidades**

- ⚠️ No hay **invitación por correo** (enlace firmado o contraseña temporal
  aleatoria + `Password::sendResetLink`). Hoy la contraseña viaja por WhatsApp o
  correo personal.
- ⚠️ No se obliga a cambiar la contraseña en el primer ingreso.
- ⚠️ No hay política de expiración/rotación ni bloqueo por inactividad.
- ⚠️ Los inicios de sesión no generan evento auditable (solo `last_login_at`);
  no hay alerta de acceso desde IP nueva.
- ⚠️ 2FA existe a nivel de columnas y Fortify, pero no se exige a `admin`.

---

## 2. CRM — Clientes

**Propósito.** Mantener el padrón de clientes y prospectos, sus contactos, sus
documentos y el estado de su deuda.

**Actores.** `admin` y `operador` (el operador no puede borrar; ver
`operacion.md` §6).

**Entidades.** `Client` (`name`, `tax_id`, `address`, `status`
`Cliente|Prospecto`, `source`, `regimen_fiscal`
`persona_fisica|persona_moral`), `Contact` (contactos del cliente), documentos
en Media Library (colección por cliente), `Quote`/`ClientPayment` (solo lectura
para el expediente).

**Flujo actual**

1. 👤 Alta en *Clientes → Nuevo*: `ClientController::store` valida y, dentro de
   una transacción, crea el cliente y sus contactos (`contacts()->createMany`).
2. 🤖 Alta auditada por `AuditObserver`.
3. 👤 Se suben documentos (constancia fiscal, contratos, identificaciones) con
   `clients.documents.upload`; se borran con `clients.documents.delete`.
4. 👤 Se clasifica el origen (`source`) y el estado (`Prospecto` mientras no
   compre, `Cliente` cuando ya compró).
5. 🤖 **Promoción automática a cliente**: cuando una cotización pasa a
   `Aceptado` (`Quote::booted()`) o cuando un pago cubre el total
   (`QuoteBalanceService::promoteProspectClient`), el prospecto se convierte en
   `Cliente`.
6. 👤 En la ficha se consultan cotizaciones (`Aceptado`/`Pagado`), pagos y
   saldo; el cálculo se hace al vuelo, no se almacena.
7. 👤 Edición con `update` (misma transacción de contactos) y borrado con
   `destroy` (físico: **no hay `SoftDeletes` en ningún modelo**).

**Estados.** `Prospecto` → `Cliente` (automático al aceptar/pagar). No existe
`Inactivo`, `Moroso` ni etapas de pipeline.

**Qué está automatizado.** Promoción de prospecto; auditoría; agregados de
deuda/cotizaciones calculados en lectura; validación de RFC/régimen fiscal.

**Qué sigue manual.** Capturar prospectos, decidir el `source`, subir documentos
y mantenerlos vigentes, corregir datos fiscales, decidir cuándo un prospecto se
descarta.

**Huecos y oportunidades**

- ⚠️ No hay **detección de duplicados** por `tax_id`, correo o teléfono: dos
  capturas del mismo prospecto conviven y duplican deuda en el Dashboard.
- ⚠️ No hay **checklist de documentos** ni recordatorio de documentos faltantes
  o vencidos (constancia fiscal anual).
- ⚠️ Sin pipeline de prospectos (etapas, probabilidad, próxima acción): el CRM
  es un padrón, no un embudo.
- ⚠️ Sin exportación (CSV/Excel) del padrón ni de la cartera.
- ⚠️ El borrado es físico y arrastra cotizaciones/pagos por claves foráneas; no
  hay archivo muerto.
- ⚠️ `ContactController` existe pero está **vacío** (scaffold): los contactos
  solo se gestionan dentro del formulario del cliente.

---

## 3. Cotizaciones (CRM)

**Propósito.** Convertir una oportunidad (lead web o cotización interna) en un
documento con montos, impuestos, vigencia y seguimiento hasta el cobro.

**Actores.** `admin`/`operador` (crean, editan, cambian estado, adjuntan
facturas); prospecto (solo envía el formulario público).

**Entidades.** `Quote`: `quote_code`, `public_token`, `title`, `description`,
`amount` (*total cotizado*), `accepted_subtotal` (*total aceptado*),
`percentage_discount`, `needs_invoice`, `regimen_fiscal`, `aplica_retencion`,
`amount_usd`, `budgeted_hours`, `status`, `origin` (`Interno|Web`), `valid_until`,
`sent_at`/`accepted_at`/`rejected_at`/`paid_at`, `viewed_at`/`views_count`, datos
de lead (`client_name`, `client_email`, `client_phone`, `company`, `industry`,
`employees`, `calculator_payload`), `user_id` (nullable en leads web) y media de
facturas. `QuoteItem`: servicios cotizados (cantidad, precio unitario,
*incluido*, obligatorio, aceptado). `QuoteResponse`: hilo de
aceptación/rechazo/comentarios entre cliente y equipo.

**Estados y transiciones** (`QuoteController::updateStatus`, validado también en
el backend):

| Desde | Hacia permitido | Efecto automático |
| --- | --- | --- |
| `Pendiente` | `Enviado` | `sent_at = now()` si estaba vacío |
| `Enviado` | `Aceptado`, `Rechazado` | `accepted_at` / `rejected_at` |
| `Rechazado` | `Aceptado`, `Enviado` | `accepted_at` si aplica |
| `Aceptado` | `Enviado`, `Rechazado` | `rejected_at` si aplica |
| `Pagado` | `Aceptado` | Solo para revertir un pago eliminado |
| Cualquiera activo | `Pagado` | `paid_at` = fecha del último pago; `accepted_at` si faltaba |

`Pendiente` **no** es un destino válido en `updateStatus`: se asigna solo al
crear. `Pagado` también se alcanza automáticamente por pagos (§4).

**Dinero: total cotizado vs total aceptado**

- `amount` es la suma de los conceptos **con precio** (todo lo cotizado).
- `accepted_subtotal` es la suma de los conceptos que el cliente marcó como
  aceptados. Mientras sea `NULL` se cobra `amount` (cotizaciones antiguas y
  montos globales).
- Sobre esa base (`Quote::contractBase()`) se aplica el descuento, el IVA 16 % y
  la retención RESICO 1.25 %. `App\Services\QuoteTotalsService` es la única
  fuente de esa aritmética; `QuoteBalanceService` compara los pagos contra el
  total resultante.
- El total aceptado **no se congela**: si el admin edita una cotización ya
  aceptada (agrega un servicio, corrige un precio o desmarca un concepto), se
  recalcula y el saldo se mueve con él. El mensaje de guardado informa el nuevo
  total aceptado.

**Link público (solo WhatsApp)**

- `quotes.public_token` arma `GET /cotizacion/{token}` (`quotes.public.show`),
  sin sesión ni contraseña. Se comparte desde *Cotizaciones → Compartir* o desde
  el detalle; no se envía correo.
- El cliente ve el mismo documento imprimible, marca los servicios que quiere,
  **acepta** (parcial o total), **rechaza** con motivo o **comenta**. Las rutas
  `quotes.public.accept|reject|comment` llevan `throttle:10,1` (20 en
  comentarios).
- Trazabilidad: `viewed_at` y `views_count`; la primera visita pasa la
  cotización de `Pendiente` a `Enviado` y fija `sent_at`. Aceptar o rechazar
  deja un renglón en `quote_responses` con `items_snapshot` y el subtotal
  aceptado; el equipo responde desde el panel (`quotes.responses.store`).
- `valid_until` sí bloquea el link para aceptar/rechazar; una cotización
  `Pagado` o `Aceptado` ya no se puede aceptar de nuevo.
- El link se puede revocar regenerando `public_token`.

**Flujo interno (hoy)**

1. 👤 *Cotizaciones → Nueva*: `store` valida cliente, título, tipo de pago,
   descuento %, IVA/retención, horas presupuestadas y, en modo **conceptos**,
   los servicios con su precio. El monto se calcula de los servicios; un
   concepto sin precio se muestra como *incluido*. Nace `status=Pendiente`,
   `origin=Interno`, con `quote_code` y `public_token`.
2. 🤖 Alta auditada (`AuditObserver`).
3. 👤 Se comparte el **link público** por WhatsApp; desde ahí se revisa,
   imprime o guarda el PDF del documento que ve el cliente.
4. 👤 Al abrirlo el cliente, 🤖 pasa a `Enviado` (`sent_at`) y se registra la
   visita.
5. 👤 El cliente acepta o rechaza desde el link; 🤖 se guarda
   `accepted_subtotal`, `accepted_at`/`rejected_at` y la respuesta en el hilo.
   Si se acepta y el cliente era `Prospecto`, 🤖 el hook de `Quote` lo promueve
   a `Cliente`. El equipo también puede marcar `Aceptado`/`Rechazado` a mano.
6. 👤 Se registran pagos (§4); 🤖 el saldo actualiza el estado a `Pagado` cuando
   se cubre el total contractual.
7. 👤 Se adjunta la factura (PDF) en la colección de medios (`quotes.invoices.*`)
   y se ajustan fechas históricas con `quotes.updateDates` si hizo falta.
8. 👤 Con la cotización `Aceptado`/`Pagado` se puede crear el proyecto (§5).

**Flujo lead web**

1. 👤 El prospecto llena el formulario de la landing (incluye calculadora
   financiera opcional) → `POST /quote-request`, con `throttle:10,1`.
2. 🤖 Se crea un `Quote` con `origin=Web`, `status=Pendiente`, `amount=0`,
   `user_id=null`, `valid_until = hoy + 30 días`, datos de contacto del lead y un
   resumen legible de la calculadora dentro de `description`.
3. 🤖 Se encola `LeadNotification` a `config('dtw.lead_email')`.
4. 👤 Alguien del equipo revisa el lead en *Cotizaciones* y lo convierte en
   cotización real (monto, alcance, condiciones), o lo descarta.
5. ⚠️ El lead **no crea un `Client`** automáticamente: el prospecto vive como
   cotización hasta que se decida darlo de alta.

**Qué está automatizado.** Máquina de estados con validación y fechas; cálculo
del monto desde los conceptos y del total aceptado; link público de aceptación
con su hilo de respuestas; registro de visitas (la primera pasa a `Enviado`);
promoción de prospecto; sincronización de estado por pagos; auditoría; correo al
equipo por lead web; folio y vigencia inicial; resumen de la calculadora en el
lead.

**Qué sigue manual.** Compartir el link con el cliente (WhatsApp), dar
seguimiento, responder dudas desde el panel, capturar facturas, convertir leads
web en clientes y en cotizaciones con monto, prorrogar `valid_until` y decidir
si se reactiva una cotización rechazada.

**Huecos y oportunidades**

- ⚠️ Sin **recordatorios de seguimiento** (p. ej. "Enviado hace 5 días sin
  respuesta") ni alerta de `valid_until` próxima a vencer.
- ⚠️ El link no vence por sí mismo: para revocarlo hay que regenerar
  `public_token` (hoy no hay botón en el panel).
- ⚠️ Sin plantillas de alcance/entregables ni versionado de cotizaciones.
- ⚠️ Sin exportación ni métricas de conversión lead → cotización → pagada (el
  Dashboard solo cuenta estados).
- ⚠️ `Pagado` no se puede editar: el botón queda deshabilitado y el servidor
  rechaza el guardado, así que para corregir un monto cobrado primero se
  revierte a `Aceptado`.

---

## 4. Pagos de clientes

**Propósito.** Registrar cobros (con comprobante) y mantener el saldo real de
cada cotización.

**Actores.** `admin` y `operador` (el operador puede crear, pero **no** editar ni
borrar pagos; ver `operacion.md` §6).

**Entidades.** `ClientPayment` (`client_id`, `quote_id` nullable, `amount`,
`payment_date`, `notes`, `receipt`), archivo en `storage/app/public/receipts`.

**Flujo actual**

1. 👤 Desde la ficha del cliente o del pago, se captura monto, fecha, nota y
   comprobante (PDF/JPG/PNG, máx. 5 MB) → `ClientPaymentController::store`.
2. 🤖 El archivo se guarda en el disco `public` y el pago queda auditado.
3. 🤖 `ClientPaymentObserver` (evento `saved`) recalcula la cotización con
   `QuoteBalanceService::syncStatus`:
   - saldo cubierto → `Pagado` (+ `paid_at`, `accepted_at`, promoción de
     prospecto);
   - saldo pendiente tras reducir/eliminar → regresa a `Aceptado`;
   - si el pago cambió de `quote_id`, resincroniza **las dos** cotizaciones.
4. 👤 Al editar, se puede reemplazar el comprobante (el anterior se borra del
   disco); al eliminar, también se borra el archivo.
5. 🤖 Los cambios quedan en la bitácora (monto, fechas y notas; el binario del
   comprobante no se guarda en `activity_logs`).

**Estados.** El pago no tiene estado propio (no hay "pendiente de
confirmación", "reembolsado" ni "cancelado"). Lo que cambia es el estado de la
cotización.

**Qué está automatizado.** Sincronización de estado/fechas de la cotización;
promoción del cliente; borrado/limpieza de comprobantes; auditoría.

**Qué sigue manual.** Capturar cada pago, decidir a qué cotización aplica,
conciliar contra el banco, emitir/adjuntar la factura en la cotización, resolver
pagos duplicados o mal capturados (con el riesgo de revertir `Pagado`).

**Huecos y oportunidades**

- ⚠️ Un pago solo puede apuntar a **una** cotización: no hay aplicación
  multi-cotización ni pagos a cuenta sin cotización que afecten saldo.
- ⚠️ Sin **estado de cuenta** ni recordatorio de cobro al cliente (correo con
  saldo y fecha límite).
- ⚠️ Sin conciliación bancaria, sin CFDI y sin control de moneda
  (`amount_usd` existe en la cotización, pero el pago no registra moneda).
- ⚠️ Sin antigüedad de saldos (aging) ni reporte de cartera vencida.
- ⚠️ No hay reembolsos ni notas de crédito: se resuelve editando/borrando pagos,
  lo que reescribe el historial (solo queda rastro en `activity_logs`).
- ⚠️ Los pagos de TPSP (`amount_paid` en movimientos) son un circuito aparte
  (ver §10): no hay una vista financiera única entre cotizaciones y TPSP.

---

## 5. PMS — Proyectos, tareas y registro de tiempo

**Propósito.** Ejecutar lo vendido: planear el proyecto, repartir tareas y medir
horas reales contra horas presupuestadas.

**Actores.** `admin`/`operador` (crean proyecto, asignan miembros) y cualquier
usuario asignado (mueve sus tareas, registra tiempo).

**Entidades.**
`Project` (`client_id`, `quote_id`, `name`, `description`, `status`,
`start_date`, `end_date`, `budget`, `budgeted_hours`, `total_invested_minutes`)
con miembros (`project_user`);
`Task` (`project_id`, `assigned_to`, `title`, `description`, `estimated_hours`,
`status`, `priority`, `is_high_priority`, `start_date`, `end_date`,
`total_invested_minutes`);
`TimeLog` (`task_id`, `user_id`, `start_time`, `end_time`, `duration_minutes`,
`notes`).

**Estados.**

| Entidad | Estados | Quién los cambia |
| --- | --- | --- |
| `Project` | `Pendiente`, `En proceso`, `Completado`, `Pausado`, `Cancelado` | 🤖 por tareas; 👤 manual en `projects.updateStatus` |
| `Task` | `Pendiente`, `En proceso`, `Completada` | 👤 Kanban (`tasks.updateStatus`) / formulario |

**Flujo actual**

1. 👤 *Proyectos → Nuevo*: `ProjectController::store` pide nombre, cliente,
   cotización (solo `Aceptado`/`Pagado` **sin** proyecto), fechas, presupuesto,
   horas presupuestadas y miembros. Nace `status=Pendiente`.
2. 🤖 Si viene de cotización, se escribe `quotes.project_id` y se sincronizan
   miembros con `project_user`.
3. 👤 Se crean tareas (`TaskController::store`): título, responsable, fechas y
   prioridad. Nacen `Pendiente`; 🤖 el responsable se agrega al proyecto
   (`syncWithoutDetaching`) y se recalcula el estado del proyecto.
4. 👤 El responsable mueve la tarjeta en el Kanban (`tasks.updateStatus`):
   - a **`En proceso`** → 🤖 fija `start_date` (si faltaba) y abre un `TimeLog`
     con `start_time = now()` (sin `end_time`);
   - fuera de **`En proceso`** → 🤖 cierra el `TimeLog` abierto más reciente,
     calcula `duration_minutes` y suma minutos a la tarea y al proyecto;
   - a **`Completada`** → 🤖 fija `end_date` (si faltaba).
5. 🤖 `TaskObserver` recalcula el proyecto en cada alta/cambio de estado/borrado:
   todas `Completada` → proyecto `Completado`; si había `En proceso` → `En
   proceso`; si no → `Pendiente`. **Nunca toca** proyectos `Pausado` o
   `Cancelado`, y no hace nada si el proyecto se quedó sin tareas.
6. 👤 En *Editar tarea* se corrigen los minutos de cada `TimeLog`; 🤖 solo se
   aplica la **diferencia** a `total_invested_minutes` de tarea y proyecto (los
   logs abiertos, sin `duration_minutes`, se ignoran).
7. 👤 Al eliminar una tarea se borran sus `TimeLog` y se restan sus minutos del
   proyecto; 🤖 se recalcula el estado.
8. 👤 `projects.print` y las vistas muestran horas invertidas vs
   `budgeted_hours`; `projects.index` filtra por búsqueda, estado y cliente.

**Qué está automatizado.** Transición de estado del proyecto por tareas;
apertura/cierre de `TimeLog` al mover la tarjeta; cronometraje por diferencia;
suma/resta de minutos a tarea y proyecto; alta automática del responsable como
miembro; vínculo cotización → proyecto.

**Qué sigue manual.** Decidir horas presupuestadas, descomponer el alcance en
tareas, elegir prioridades, ajustar minutos a mano, pausar/cancelar el proyecto,
detectar desviaciones.

**Huecos y oportunidades**

- ⚠️ `estimated_hours` existe pero **no se compara** con lo invertido: no hay
  alerta de tarea/proyecto pasado de horas.
- ⚠️ No hay **aviso por tarea vencida** (`end_date < hoy` y ≠ `Completada`) ni
  recordatorio de tareas sin responsable o sin fechas.
- ⚠️ El cronómetro depende de mover la tarjeta: si alguien deja la tarea en `En
  proceso` días, el `TimeLog` abierto infla las horas (no hay cierre automático
  ni tope).
- ⚠️ No se registra **costo por hora** ni se compara con `budget`: no hay
  rentabilidad por proyecto.
- ⚠️ No hay dependencias entre tareas, subtareas, adjuntos ni comentarios.
- ⚠️ `TimeLogController` es un **scaffold vacío**: no existe CRUD directo de
  tiempos ni reporte de horas por persona/cliente.
- ⚠️ No hay plantillas de proyecto ni clonado para trabajo repetitivo.
- ⚠️ No hay línea base ni historial de reprogramaciones.

---

## 6. Pomodoro y control de foco

**Propósito.** Medir sesiones de trabajo enfocado del usuario y pausar/reactivar
automáticamente sus tareas activas al ritmo del temporizador.

**Actores.** Cualquier usuario autenticado (rutas API con `auth:sanctum`).

**Entidades.** `PomodoroSetting` (`work_minutes`, `break_minutes`,
`long_break_minutes`, `sessions_before_long_break`), `PomodoroSession`
(`user_id`, `type` `work|break`, `completed_at`), `TimeLog` (reutiliza el
cronómetro del §5).

**Flujo actual**

1. 👤 El usuario abre el widget; `GET /api/pomodoro/settings` devuelve sus
   ajustes (defaults 25/5/15 min y 4 sesiones).
2. 👤 Ajusta duraciones → `POST /api/pomodoro/settings` con `updateOrCreate`;
   todos los campos son enteros ≥ 1.
3. 👤 Al iniciar un bloque de trabajo, el frontend llama
   `POST /api/pomodoro/pause-tasks`: 🤖 busca **todas** sus tareas `En proceso`,
   cierra el `TimeLog` abierto (si pasó ≥ 1 min suma los minutos a tarea y
   proyecto; si no, borra el log) y regresa cada tarea a `Pendiente`.
4. 👤 Al terminar la pausa, `POST /api/pomodoro/resume-tasks`: 🤖 toma **la tarea
   `Pendiente` más reciente** (`updated_at`), le abre un `TimeLog` nuevo y la
   pasa a `En proceso`.
5. 👤 Al completar un bloque, `POST /api/pomodoro/log-session` guarda
   `{type, completed_at=now()}` en `pomodoro_sessions`.
6. 👤 El usuario revisa sus sesiones en el Dashboard.

**Qué está automatizado.** Persistencia de preferencias; pausa masiva con cierre
de `TimeLog` y acumulación de minutos; reanudación de la tarea más reciente;
registro de sesiones.

**Qué sigue manual.** Iniciar/detener el temporizador, elegir la tarea, leer e
interpretar las métricas, decidir descansos.

**Huecos y oportunidades**

- ⚠️ `pauseActiveTasks` pausa **todas** las tareas en proceso del usuario, no
  solo la del bloque: si trabajaba en dos frentes, ambos se detienen.
- ⚠️ `resumePausedTasks` reanuda únicamente **una** tarea (la más reciente), así
  que un ciclo de pausa/reanudación va perdiendo tareas activas.
- ⚠️ `PomodoroSession` no guarda `task_id` ni `project_id`: no se puede saber en
  qué se gastó el foco ni cruzar foco vs horas facturables.
- ⚠️ Sin notificación de fin de bloque ni integración con calendario/escritorio.
- ⚠️ Las rutas están en `routes/web.php` bajo `auth:sanctum` sin `throttle`
  explícito.
- ⚠️ Las sesiones no se depuran (no hay `prune` para `pomodoro_sessions`).

---

## 7. Hostings

**Propósito.** Llevar el inventario de servicios de hosting de clientes, sus
credenciales, URLs alojadas, cobros y vencimientos.

**Actores.** `admin`/`operador` (alta y mantenimiento); el cliente no tiene
acceso.

**Entidades.** `HostingClient` (`client_id`, `hosting_type` `Interno|Externo`,
`service_provider`, `support_credentials` (JSON), `start_date`,
`next_payment_date`, `payment_amount`, `billing_cycle` `Mensual|Anual`,
`hosted_urls` (array de strings), `status`, `notes`);
`HostingPayment` (`hosting_client_id`, `amount`, `payment_date`, `notes`,
`receipt_path`).

**Estados.** `Activo`, `Suspendido`, `Cancelado` (`updateStatus` o edición).
`Interno` = DTW cobra el hosting; `Externo` = solo se lleva registro (sin fechas
ni monto de cobro).

**Flujo actual**

1. 👤 *Hostings → Nuevo*: `store` valida cliente, tipo, proveedor, fechas,
   ciclo, monto, estado, URLs y credenciales.
2. 🤖 Si es `Interno` y tiene `start_date` + `billing_cycle`, calcula
   `next_payment_date` (+1 mes o +1 año). Si es `Externo`, 🤖 anula
   `next_payment_date`, `payment_amount` y `billing_cycle`.
3. 🤖 Normaliza `hosted_urls` a un arreglo de strings y descarta credenciales
   vacías del JSON.
4. 👤 Se registra el pago con comprobante (`storePayment`): 🤖 guarda el archivo
   en `receipts` (disco `public`) y, si es `Interno` con
   `next_payment_date`, lo **avanza** un ciclo (mes/año).
5. 👤 Cambios de estado manuales (`Activo`/`Suspendido`/`Cancelado`).
6. 👤 Al eliminar, el registro y sus pagos se borran físicamente.

**Qué está automatizado.** Cálculo inicial y avance del siguiente pago;
normalización de URLs/credenciales; guardado del comprobante; anulación de
campos de cobro en `Externo`.

**Qué sigue manual.** Avisar al cliente del vencimiento, verificar que pagó,
renovar con el proveedor, suspender/dar de baja el servicio, rotar credenciales.

**Huecos y oportunidades**

- ⚠️ **No hay recordatorio de vencimiento** (`next_payment_date`): ni correo al
  cliente, ni alerta interna, ni tarea automática. Es el hueco con mayor riesgo
  de pérdida de ingreso recurrente.
- ⚠️ **Nada se audita**: `HostingClient` y `HostingPayment` no están en
  `AUDITED_MODELS`, incluidas las credenciales de soporte.
- ⚠️ `support_credentials` se guarda en JSON **sin cifrar** en la base.
- ⚠️ El avance de `next_payment_date` ocurre con **cualquier** pago, sin validar
  monto ni que el ciclo esté completo: un abono parcial mueve la fecha.
- ⚠️ Los pagos de hosting no entran a la cobranza general (§4) ni al Dashboard:
  no suman a la cartera.
- ⚠️ Sin historial de renovaciones con el proveedor ni control de costo vs.
  precio cobrado (margen por hosting).

---

## 8. Recursos Web (contenido de la landing)

**Propósito.** Administrar el contenido público que alimenta el sitio: portafolio,
proyectos propios, logos de clientes, publicidad y el tema del splash.

**Actores.** `admin` (CRUD de contenido); visitantes del sitio (solo lectura).

**Entidades.** `WebContent` (`type` `portfolio|own_projects|client_logos|
advertising`, `spanish_title`, `english_title`, `subtitle`, `spanish_content`,
`english_content`, `link_url`, `link_text`, `is_published`, `publish_date`,
`end_date`, `sort_order`) con Media Library en colecciones por `type` y
`cover`; `SiteSetting` (clave `splash_theme`).

**Estados.** Binario `is_published` (true/false) acotado por ventana temporal
`publish_date` → `end_date`.

**Flujo actual**

1. 👤 *Recursos Web → Nuevo*: `store` valida tipo, títulos, contenido, enlace,
   galería (`required_without:cover`, imágenes ≤ 2 MB) y `end_date`.
2. 🤖 Guarda el registro y las imágenes en la colección del `type`; la portada
   va a `cover`.
3. 👤 Edición bilingüe (`update`): agrega `new_images`, reemplaza o quita la
   portada (`remove_cover`).
4. 🤖 `LandingController` solo muestra contenido con `is_published = true`,
   ordenado por `sort_order`, y con `publish_date` ya cumplida.
5. 👤 Publicación manual: se marca `is_published` al estar listo.
6. ⏱️ `content:unpublish-expired` (diario 01:00) pone `is_published = false` a
   todo lo que tenga `end_date < now()`. **No republica** ni avisa.
7. 👤 El tema del splash se guarda con `updateSplashTheme` en `SiteSetting`.
8. 👤 Al borrar contenido se borra el registro; las imágenes se eliminan una por
   una con `destroyMedia`.

**Qué está automatizado.** Despublicación por caducidad; filtrado y orden en la
landing; conversión de imágenes y portada vía Media Library.

**Qué sigue manual.** Redactar los dos idiomas y mantenerlos sincronizados, subir
imágenes, ordenar, decidir qué se publica, avisar cuando algo caduca, limpiar
imágenes huérfanas.

**Huecos y oportunidades**

- ⚠️ **`publish_date` no se programa**: una pieza con fecha futura no aparece
  sola al llegar el día; requiere que alguien la publique a mano.
- ⚠️ No hay aviso previo de caducidad (p. ej. 7 días antes de `end_date`).
- ⚠️ `WebContent` y `SiteSetting` **no se auditan**: no se sabe quién publicó o
  despublicó.
- ⚠️ Sin traducción asistida ni validación de que `english_*` esté completo: es
  fácil publicar un texto solo en español.
- ⚠️ Sin vista previa ni historial de versiones del contenido.
- ⚠️ `own_projects` (proyectos propios mostrados en la landing) **no se
  sincroniza** con `Project` del PMS: se captura dos veces.

---

## 9. Eventos (convocatorias, registros y ganadores)

**Propósito.** Publicar convocatorias en la landing, recibir registros del
público y publicar ganadores.

**Actores.** `admin` (crea/edita/publica eventos y ganadores); público (se
registra sin cuenta).

**Entidades.**
`Event` (`slug`, títulos/descripciones/reto/premios en `es`/`en`, `event_date`,
`registration_starts_at`, `registration_ends_at`, pregunta personalizada
(`custom_field_label_*`, `custom_field_placeholder_*`, `custom_field_required`),
`is_published`, `sort_order`, imagen en Media Library);
`EventRegistration` (`event_id`, `name`, `business_name`, `phone`,
`custom_field_label` (snapshot), `custom_answer`, `locale`, `ip_address`,
`user_agent`);
`EventWinner` (`event_id`, `event_registration_id`, nombre, negocio, premio y
nota bilingües, `awarded_at`, `is_published`, `sort_order`).

**Estados (calculados, nunca almacenados).** `draft` (no publicado), `upcoming`
(antes de `registration_starts_at`), `open` (ventana abierta), `closed`
(terminó y **sin** ganadores publicados), `finished` (terminó y **con** ganadores
publicados). `can_register` es verdadero solo en `open`.

**Flujo actual**

1. 👤 *Eventos → Nuevo*: título/descripcion/reto/premios en ambos idiomas,
   `event_date`, ventana de registro, pregunta personalizada y `is_published`.
2. 👤 `togglePublish` publica o despublica; la landing solo lista eventos
   publicados y `EventRegistrationController` aborta con 404 si el evento no está
   publicado.
3. 👤 El visitante llena el formulario público: nombre, negocio (opcional),
   teléfono, respuesta a la pregunta (obligatoria si `custom_field_required`) y
   honeypot `website` (`prohibited`).
4. 🤖 Validaciones: teléfono normalizado a dígitos, mínimo 10; **no se permite el
   mismo teléfono dos veces en el evento**; se guarda `ip_address` y
   `user_agent`; se congela la etiqueta de la pregunta en el registro.
5. 🤖 Se encola `EventRegistrationNotification` al equipo.
6. 👤 Cuando cierra la convocatoria, `Admin\EventWinnerController` da de alta
   ganadores (puede enlazar un `event_registration_id` o capturar nombre suelto),
   con premio/nota bilingües y `is_published`.
7. 🤖 Al publicar al menos un ganador, el estado del evento pasa de `closed` a
   `finished` y la landing muestra la sección de ganadores.
8. 👤 Edición/borrado manual de eventos, registros y ganadores.

**Qué está automatizado.** Cálculo de estado y de `can_register`; bloqueo de
registros fuera de ventana o en eventos no publicados; anti-duplicado por
teléfono; honeypot anti-bot; snapshot de la pregunta; correo al equipo; paso a
`finished` al publicar ganadores.

**Qué sigue manual.** Redactar contenido bilingüe, abrir/cerrar la ventana
(fechas), elegir y publicar ganadores, avisar a los participantes, limpiar
registros falsos.

**Huecos y oportunidades**

- ⚠️ **No se avisa a los participantes**: ni confirmación al registrarse (solo se
  notifica al equipo) ni correo de "ganaste". El registro no pide correo, solo
  teléfono, así que no hay canal automático.
- ⚠️ Sin exportación de registros (CSV) para sorteo o contacto.
- ⚠️ El anti-duplicado es **solo por teléfono** dentro del mismo evento; no hay
  captcha real ni límite por IP (solo se almacena).
- ⚠️ `Event`, `EventRegistration` y `EventWinner` **no están auditados**.
- ⚠️ No hay notificación al equipo cuando la ventana de registro abre o cierra.
- ⚠️ Sin plantilla de sorteo: la selección de ganador es 100 % manual y no queda
  registro de cómo se eligió.
- ⚠️ Los registros no se depuran nunca (crecen indefinidamente, con datos
  personales).

---

## 10. Métricas de visitas (analítica del sitio)

**Propósito.** Saber cuántas personas visitan el sitio público, desde dónde,
con qué dispositivo y qué páginas ven, sin depender de Google Analytics.

**Actores.** `admin` (consulta); visitantes del sitio (generan los datos sin
interactuar).

**Entidades.** `PageVisit` (`path`, `route_name`, `referrer`, `referrer_host`,
`user_agent`, `visitor_id`, `session_id`, `ip_hash`, `device`
`desktop|mobile|tablet|bot`, `browser`, `platform`, `is_bot`, `visited_at`).

**Flujo actual**

1. 🤖 `TrackPageVisits` corre en **todo** el sitio (`handle` + `terminate`): en
   `handle` asigna/lee la cookie `dtw_vid` (1 año) para identificar visitantes
   recurrentes.
2. 🤖 En `terminate` (después de responder, sin latencia para el usuario)
   decide si registra: solo `GET`, solo `200`, solo `text/html`, no recargas
   parciales de Inertia, no `landing.splash`, no prefijos internos (`admin`,
   `dashboard`, `api`, `tpsp`, `login`, `build`, `storage`…) y no rutas con
   extensión de archivo.
3. 🤖 Clasifica el `user_agent` (bot por regex; dispositivo, navegador y sistema)
   y guarda `ip_hash = sha256(ip|APP_KEY)` (no la IP en claro).
4. 👤 `admin` entra a *Métricas de Visitas* y elige periodo: `mode=week`
   (`o-\WW`) o `mode=month` (`Y-m`).
5. 🤖 `VisitAnalyticsController` calcula KPIs: vistas, visitantes únicos,
   sesiones (`session_id` o `visitor_id`), vistas/visitante, rebote (sesiones con
   1 vista), duración media de sesión, páginas distintas, nuevos vs recurrentes,
   mejor día y hora pico.
6. 🤖 Series diaria, por hora y por día de la semana; top páginas, referrers
   (`Directo` / `Navegación interna` / dominios), dispositivos y navegadores.
7. 👤 Con eso se decide qué contenido promocionar o corregir.

**Qué está automatizado.** Captura pasiva de cada visita; identificación de
visitante recurrente; exclusión de bots y de tráfico interno; agregación de todos
los KPIs al vuelo; comparación contra el periodo anterior.

**Qué sigue manual.** Interpretar los datos, definir metas, decidir acciones de
contenido o campañas.

**Huecos y oportunidades**

- ⚠️ **No hay conversión**: no se cruza la visita con el lead (§3) ni con el
  registro a eventos (§9). No se sabe qué página produce cotizaciones.
- ⚠️ La sesión se agrupa por `session_id` **o** `visitor_id`: dos visitas del
  mismo visitante en días distintos comparten `visitor_id`, lo que puede inflar
  la duración media de sesión.
- ⚠️ Sin UTM ni campañas: solo se guarda `referrer`, así que el tráfico de redes
  suele caer en "Directo".
- ⚠️ **Sin depuración**: `page_visits` crece sin límite (no hay `prune` en el
  scheduler) y las consultas usan `HOUR()`, `WEEKDAY()`, `TIMESTAMPDIFF`
  (MySQL), lo que complica migrar de motor.
- ⚠️ Sin exportación ni alerta de caída de tráfico.
- ⚠️ Sin consentimiento de cookies ni aviso de privacidad enlazado al tracking.

---

## 11. Dashboard (tablero de dirección)

**Propósito.** Vista única de la salud del negocio: cotizaciones, deuda por
cliente, proyectos, cobros del mes, hostings por vencer y desempeño del equipo.

**Actores.** `admin` (ve todo); `operador` (ve el tablero con el alcance que
permiten las policies).

**Entidades.** Solo lectura agregada de `Quote`, `Client`, `ClientPayment`,
`Project`, `Task`, `TimeLog`, `HostingClient`, `User`.

**Flujo actual**

1. 🤖 `DashboardController::index` arma en una sola carga:
   - conteo de cotizaciones por estado;
   - deuda por cliente (`quotes` en `Aceptado`/`Pagado` menos pagos);
   - totales de proyectos y por estado; KPI de completados;
   - hostings `Activo` con `next_payment_date` en el mes corriente;
   - desempeño por usuario (minutos, tareas por estado, si está activo);
   - facturado vs utilidad de cotizaciones `Aceptado`/`Pagado`;
   - pagos por mes del año.
2. 👤 El usuario hace clic en un KPI y se abre el detalle vía endpoints JSON:
   `dashboard.quotes.data`, `dashboard.projects.data`,
   `dashboard.financials`, `dashboard.weekly-performance`.
3. 🤖 Los pagos se separan por `payment_type` (`quote` vs `hosting`) en las
   gráficas anuales.

**Qué está automatizado.** Cálculo de todos los KPIs; series mensuales; detalle
bajo demanda; comparación de desempeño por persona.

**Qué sigue manual.** Interpretar, decidir y actuar (no hay alertas ni metas).

**Huecos y oportunidades**

- ⚠️ **Divergencia de cálculo de deuda**: el Dashboard suma con SQL
  `amount * (1 − descuento) * (1.16 si factura)` y **no resta la retención ISR**,
  mientras que `Quote::final_amount` / `QuoteBalanceService` sí la restan. En
  cotizaciones con `aplica_retencion` el saldo del Dashboard es mayor que el
  saldo real y puede marcar deuda ya cobrada.
- ⚠️ La deuda se agrupa por `quotes.client_id`: las cotizaciones con
  `client_id = null` (leads web) **no aparecen** en la cartera.
- ⚠️ Los pagos de hosting quedan fuera de la deuda y de la cobranza.
- ⚠️ Sin periodo comparable (mes actual vs anterior) ni metas.
- ⚠️ Todo se calcula en cada carga: con muchos registros el tablero se vuelve
  lento (no hay caché ni tabla de resumen).
- ⚠️ `getWeeklyPerformance` filtra `time_logs` por `created_at`, no por
  `start_time`: un log abierto se cuenta en la semana en que se creó, aunque el
  trabajo fuera de otra.

---

## 12. TPSP — Producción, inventario y ventas

**Propósito.** Fabricar y vender un catálogo propio (materiales, insumos,
empaques y kits terminados): controlar stock, producir kits a partir de sus
componentes y registrar entregas/ventas con su cobro.

**Actores.** `admin`/`operador` (todo el back-office); público (solo consulta de
inventario y ventas marcados como públicos).

**Entidades y catálogos**

- `tpspProduct`: `name`, `sku` (único, opcional), `description` (existe en la
  tabla pero **no** se captura en `store`/`update`), `is_kit`, `category`
  (`Material|Insumo|Empaque|Producto Terminado`), `stock` (numérico, puede quedar
  negativo), `unit_of_measure` (`Pieza|Mililitro|Gramo|Kit|Kilogramo|Metro|
  Rollo|Litro`), `is_public` (visible en el inventario público), imágenes en Media
  Library.
- `tpspKitComponent`: `kit_product_id`, `component_product_id`,
  `quantity_required` (receta del kit).
- `tpspProductionOrder`: `order_number` (`TPSP-0001`), `product_id`,
  `quantity_requested`, `quantity_produced`, `quantity_delivered`, `status`,
  `due_date`, `notes`.
- `tpspInventoryMovement`: `product_id`, `quantity` (+ entra / − sale), `type`
  (`Entrada de material`, `Compra`, `Consumo_Produccion`, `Entrada_Produccion`,
  `Venta`, `Ajuste`, `Devolución de producto`), `unit_price`, `total_price`,
  `amount_paid`, `payment_date`, `reference_type`/`reference_id` (polimórfico:
  orden de producción o el propio producto), `notes`.

**Estados.** Orden: `Pendiente` → `En Progreso` → `Completado`; `Cancelado` como
salida lateral. `updateStatus` solo acepta `En Progreso` y `Cancelado` (no se
puede tocar una orden ya `Completado`/`Cancelado`).

### 12.1 Catálogo y movimientos de inventario

1. 👤 *TPSP → Productos*: `TpspProductController::store/update` valida nombre,
   SKU, categoría, unidad, `stock` e `is_public` (por defecto `true` al crear y
   `false` al editar si no viene).
2. 👤 Para un kit se agregan componentes con `products.components.*`
   (`TpspKitComponentController`): producto componente + cantidad requerida.
3. 👤 Los ajustes manuales de stock se hacen con `adjustStock`
   (`POST /tpsp/products/{product}/adjust-stock`): 🤖 exige `quantity` numérica
   ≠ 0 y un `type` cualquiera (no valida el catálogo de tipos), suma/resta al
   `stock` y crea un movimiento con `reference_type = App\Models\tpspProduct`.
4. 🤖 Regla especial: una `Devolución de producto` se **bloquea** si el producto
   ya tiene `stock` negativo (obliga a regularizar con entrada o compra).
5. 👤 Los movimientos también se capturan desde *Movimientos*
   (`TpspInventoryMovementController::store`): 🤖 en una transacción crea el
   movimiento y actualiza el stock (`increment` si `quantity > 0`, `decrement` si
   es negativa); si falla el stock, no se crea el movimiento.
6. 👤 `requirements` (`GET /tpsp/products/{product}/requirements?quantity=N`)
   🤖 compara la receta del kit contra el `stock` y devuelve, por componente,
   `required_total`, `shortage` y `max_units` (kits que alcanzan).
7. 👤 `supply` (`POST /tpsp/inventory/supply`) es la **entrada rápida** de
   inventario del modal de órdenes: recibe `items[]` (`product_id`, `quantity`),
   un `type` opcional (`Entrada de material` por defecto, o `Compra`/`Ajuste`) y
   `kit_product_id`. 🤖 en una transacción bloquea cada producto con
   `lockForUpdate`, sube el `stock` y crea el movimiento con
   `reference_type = App\Models\tpspProduct`.
8. 🤖 Las ventas (`type=Venta`) exigen `unit_price` y `total_price`.
9. 👤 `movements`/`index` permiten consultar el historial por producto y filtrar
   por tipo.
10. 👤 `publicInventory` y `publicSalesHistory` exponen (sin autenticación) los
    productos `is_public` y las ventas, para la vista pública de producción.

**Qué está automatizado.** Actualización de stock ligada al movimiento dentro de
una transacción; folio y validaciones de importes; bloqueo de devoluciones sobre
stock negativo; exposición pública filtrada.

**Qué sigue manual.** Capturar cada entrada/compra/ajuste, definir la receta de
cada kit, decidir precios, conciliar el inventario físico contra el sistema.

**Huecos y oportunidades**

- ⚠️ El `stock` se puede editar **directamente** en `store`/`update` del producto
  sin generar movimiento: el inventario se puede desincronizar del historial.
- ⚠️ `adjustStock` **no valida el `type`** contra el ENUM: un valor inventado
  revienta en MySQL o queda como texto raro en SQLite; tampoco valida el signo
  contra el tipo (una `Venta` puede entrar como positiva).
- ⚠️ `description` existe en la tabla pero ningún formulario la guarda.
- ⚠️ Al capturar un movimiento, `reference_type` se fuerza a
  `tpspProductionOrder` aunque no exista orden asociada: quedan referencias
  huérfanas y el filtro por producto/orden pierde sentido.
- ⚠️ No hay **inventario físico / conteo cíclico** ni alerta de stock mínimo: los
  negativos se avisan al crear la orden (el modal de producción ya muestra los
  faltantes antes de guardar), pero nada avisa al vender ni al consultar.
- ⚠️ `tpspProduct`, `tpspKitComponent`, `tpspProductionOrder` y
  `tpspInventoryMovement` **no están auditados** y todos usan `$guarded = []`:
  cualquier columna es asignable en masa.
- ⚠️ Sin costo promedio ni valuación de inventario (solo `unit_price` de venta).
- ⚠️ Los movimientos no se pueden editar ni revertir desde la UI: un error se
  corrige con otro movimiento manual.

### 12.2 Órdenes de producción

1. 👤 *TPSP → Órdenes → Nueva*: `store` pide kit, `quantity_requested`,
   `due_date` y notas. 🤖 genera `order_number` y nace `Pendiente`.
2. 👤 Mientras se captura, `ProductionOrderModal.vue` monta
   `KitRequirementsPanel.vue`: 🤖 consulta `requirements` con el kit y la
   cantidad y **avisa al instante** qué componentes no alcanzan (`stock` vs
   `required_total`), incluidos los kits que sí se podrían producir.
3. 👤 Si falta material, ese mismo panel permite capturar cuánto entra y
   registrarlo con `supply` como `Entrada de material` ligada al kit: 🤖 repone
   el `stock` sin salir a *Productos* y el panel se refresca solo. Es opcional:
   la orden se puede crear igual y quedar en negativo con sus advertencias.
4. 🤖 Si el producto es kit, `store` **descuenta de inmediato** los componentes
   (`quantity_required × cantidad`) y crea un movimiento `Consumo_Produccion`
   por cada uno, permitiendo stock negativo y devolviendo advertencias
   (`warnings`) cuando algún componente queda en negativo.
5. 👤 `update` corrige cantidad solicitada, fecha y notas — y también
   `quantity_produced` cuando la orden ya tenía producción registrada. 🤖 ajusta
   el inventario por el **delta** (si aumenta, consume más; si baja, devuelve),
   sincroniza el stock del kit si se corrige lo producido y, si se intenta bajar
   la meta por debajo de lo ya producido **sin** mandar `quantity_produced`,
   responde `422` con `requires_production_adjustment` para que el modal pida el
   ajuste en vez de obligar a borrar la orden. El panel de materiales solo pide el
   faltante del aumento, no de toda la orden.
6. 👤 `addProgress` registra unidades terminadas: 🤖 valida el tope, sube
   `quantity_produced`, crea movimiento `Entrada_Produccion`, incrementa el
   `stock` del kit y pasa la orden a `En Progreso` si estaba `Pendiente`.
7. 👤 `deliverOrder` registra la entrega: 🤖 valida que no se entregue más de lo
   producido, crea movimiento `Venta` (con `unit_price`, `total_price`,
   `amount_paid = 0` y `created_at = delivery_date`), baja el stock del kit y
   suma `quantity_delivered`. Cuando lo entregado alcanza lo solicitado, la orden
   pasa a **`Completado`**. Devuelve el `delivery_id` recién creado.
8. 👤 `storePayment` registra abonos **múltiples** por entrega: 🤖 valida que el
   monto no exceda el saldo (`total_price − amount_paid`), guarda el abono en
   `tpsp_delivery_payments` (monto, fecha, método, nota) y recalcula
   `amount_paid` como la suma de la bitácora. `destroyPayment` elimina un abono y
   vuelve a recalcular el acumulado.
9. 👤 `summary` entrega en una sola llamada lo que necesita el modal *Gestionar*:
   avance (`requested`, `produced`, `delivered`, pendientes), entregas con su
   `balance`, `legacy_paid` (abonos anteriores a la bitácora) y totales
   vendido/pagado/saldo. `ProductionOrderManagerModal.vue` lo usa para registrar
   producción → entrega → cobro en **un solo guardado** y para ver el historial
   con el desglose de abonos y el botón de eliminar cada uno.
10. 👤 `updateStatus` solo permite pasar a `En Progreso` o `Cancelado` (y **no
    devuelve materiales**: cancelar no revierte el consumo). 🤖 `destroy`, que solo
    se permite si no hay producción ni entregas, sí reintegra al inventario todos
    los componentes de la receta (`quantity_required × quantity_requested`) con un
    movimiento `Ajuste` y luego borra la orden.

**Qué está automatizado.** Folio; aviso previo de faltantes de material y entrada
rápida de inventario desde la propia orden; consumo y devolución de componentes
por delta; corrección de la producción ya registrada sin borrar la orden; entradas
de producción y ventas como movimientos; tope de producción/entrega; cambio de
estado por avance; abonos múltiples con tope de saldo y recálculo automático del
pagado; totales vendido/pagado/saldo por orden; devolución de materiales al
**eliminar** una orden sin avance; bloqueo del doble envío del modal cuando la
orden ya se creó y solo quedan alertas por leer.

**Qué sigue manual.** Planear la orden, reportar avance, decidir precios de
venta, perseguir saldos, cancelar, devolver materiales a mano cuando se cancela.

**Huecos y oportunidades**

- ⚠️ **Cancelar no devuelve materiales**: `updateStatus = Cancelado` solo cambia
  la etiqueta y deja el consumo hecho; solo se recupera eliminando la orden
  (y solo si no hay producción ni entregas).
- ⚠️ Los abonos ya se registran y suman, pero **nada avisa al cliente** del saldo
  pendiente: no hay recordatorio, estado de cuenta ni cobranza automática.
- ⚠️ El consumo de materiales ocurre **al crear** la orden, no al producir:
  cancelar o reprogramar obliga a ajustes manuales y el inventario refleja
  consumo de cosas que aún no se fabrican.
- ⚠️ Sin alerta de orden vencida (`due_date`), de orden detenida en
  `Pendiente`/`En Progreso` ni de kit sin componentes.
- ⚠️ Sin merma, scrap ni control de calidad: lo producido siempre entra completo.
- ⚠️ Sin trazabilidad de quién produjo/entregó/cobró (la bitácora de abonos no se
  audita con usuario).
- ⚠️ Las entregas parciales no generan documento (remisión/factura) ni se ligan
  al cliente del CRM: la venta TPSP no sabe a quién se le vendió.

---

## 13. Auditoría — bitácora de cambios sensibles

**Propósito.** Saber **quién** creó, modificó o borró clientes, montos y usuarios,
con el detalle de qué campo cambió, desde qué IP y con qué dispositivo.

**Actores.** `AuditObserver` (automático, sin intervención humana); `admin`
(consulta y filtra).

**Entidades**

- `activity_logs` (`ActivityLog`): `user_id`, `action`
  (`created|updated|deleted`), `auditable_type`/`auditable_id` (polimórfico),
  `description` (etiqueta legible), `changes` (JSON), `ip_address`,
  `user_agent`, `created_at`.
- `AUDITED_MODELS` (lista cerrada en `AppServiceProvider`): `Client`,
  `ClientPayment`, `Project`, `Quote`, `Task`, `User`.

**Flujo**

1. 🤖 El observer se engancha en `boot()` para cada modelo de la lista
   (`$model::observe(AuditObserver::class)`).
2. 🤖 En `created` guarda todos los atributos visibles; en `updated` guarda solo
   los campos con cambio real en formato `{campo: {old, new}}` (un `touch()` sin
   cambios no ensucia la bitácora); en `deleted` guarda el estado previo.
3. 🤖 Nunca registra `password`, `remember_token`, secretos 2FA,
   `last_login_at`, `created_at` ni `updated_at`.
4. 🤖 `description` se arma con la etiqueta del modelo y su `name`/`title`/
   `quote_code` (máx. 255 caracteres); en consola (`artisan`) la IP y el
   user-agent se guardan en `null`.
5. 👤 *Administración → Auditoría* (`AuditLogController::index`) lista los
   registros más recientes paginados de 25 en 25 con el usuario, y filtra por
   modelo (`MODEL_FILTERS`: client, quote, payment, project, task, user), acción,
   usuario y texto libre (busca en `description` e `ip_address`).
6. ⏱️ `activity:prune --days=365` (mensual, día 1 a las 05:30) borra por bloques
   de 1,000 lo anterior a 12 meses. Piso de seguridad: `--days` nunca baja de
   **30** y acepta `--dry-run`. Retención documentada en `docs/operacion.md` §7.

**Qué está automatizado.** Registro de alta/edición/borrado sin código en los
controladores, ocultamiento de credenciales, poda por retención.

**Qué sigue manual.** Revisar la bitácora: no hay alertas, ni revisión periódica,
ni exportación.

**Huecos y oportunidades**

- ⚠️ La lista `AUDITED_MODELS` es **cerrada**: quedan fuera `HostingClient`,
  `HostingPayment`, `LandingContent`, `EventRegistration`, todo TPSP
  (`tpspProduct`, `tpspKitComponent`, `tpspProductionOrder`,
  `tpspInventoryMovement`), `ActivityLog` y los catálogos. Justo donde hay dinero
  (hostings, ventas TPSP, inventario) no hay rastro.
- ⚠️ `activity_logs` **no tiene `updated_at`** y solo indexa
  `(auditable_type, auditable_id)` y `created_at`: filtrar por usuario o acción
  no usa índice, y la UI no permite filtrar por rango de fechas.
- ⚠️ No hay exportación (CSV/PDF) ni vista de "historial de este cliente/quote"
  dentro del detalle: para reconstruir un caso hay que ir a Auditoría y buscar.
- ⚠️ Sin alertas de acciones críticas (borrado de cliente, cambio de monto,
  cambio de rol de usuario) ni revisión de accesos fallidos.
- ⚠️ Las acciones de **lectura/exportación** no se registran (descarga de datos
  personales, exportación de reportes).
- ⚠️ No hay `SoftDeletes` en ningún modelo (ver §0): un borrado es físico y la
  única evidencia que queda es la fila de `activity_logs`, sin posibilidad de
  restaurar.

---

## 14. Backlog priorizado de automatización

Criterio: **impacto** = dinero, riesgo legal/operativo o tiempo ahorrado al mes;
**esfuerzo** = cambios de esquema + pantallas + pruebas. Ordenado por prioridad
real (impacto/esfuerzo), no por módulo.

### 14.1 Ahora — alto impacto, esfuerzo bajo (1–3 días c/u)

| # | Automatización | Módulo | Por qué |
| --- | --- | --- | --- |
| 1 | **Cobranza TPSP**: saldo `total_price − amount_paid`, estado `Pagado/Parcial/Vencido` y recordatorio por correo | §12 | Hoy la venta nace con `amount_paid = 0` y nada avisa: dinero que no se cobra. |
| 2 | **Ampliar `AUDITED_MODELS`** a hostings, TPSP, eventos y contenido web | §13, §0.1 | La bitácora no cubre donde hay dinero; es una línea por modelo. |
| 3 | **Aviso de cotización por vencer / sin seguimiento** (recordatorio a operador y cliente) | §3 | `valid_until` y los estados ya existen en `Quote`: solo falta el correo programado. |
| 4 | **Alerta de hosting por vencer y pago no registrado** | §7 | Renovaciones manuales; un vencimiento no detectado tumba el sitio del cliente. |
| 5 | **Cifrar `support_credentials`** de hostings (`encrypted` cast) | §7 | Credenciales de terceros hoy en texto plano. |
| 6 | **Aviso de evento `Publicado` sin registros** y de ventana de registro por abrir/cerrar | §9 | Hoy nadie se entera de que la convocatoria está vacía o ya cerró. |
| 7 | **Stock mínimo y alerta de inventario negativo** (correo diario) | §12 | Los negativos solo se avisan al producir. |
| 8 | **Poda de `page_visits`** (`visits:prune --days=…`) | §10 | Tabla que crece sin límite; no hay retención definida. |

### 14.2 Después — alto impacto, esfuerzo medio (1–2 semanas c/u)

| # | Automatización | Módulo | Por qué |
| --- | --- | --- | --- |
| 9 | **Unificar el cálculo de deuda** en un solo servicio (hoy el Dashboard omite la retención de ISR que sí aplica `Quote::final_amount`) | §11, §3 | Dos cifras distintas del mismo dinero erosionan la confianza. |
| 10 | **Cobranza de clientes**: recordatorios escalonados por días de atraso y estado de cuenta en PDF | §4 | Los pagos se persiguen a mano. |
| 11 | **Entrega TPSP ligada al CRM** + remisión/factura y descuento de materiales al **producir**, no al crear la orden | §12 | Hoy no se sabe a quién se vendió y el inventario refleja consumo prematuro. |
| 12 | **Aviso de proyecto completado al cliente** y **detección de tareas vencidas** | §5 | `TaskObserver` ya marca el proyecto como `Completado`, pero nadie se entera ni se avisa del atraso. |
| 13 | **Resumen semanal al cliente** (avance de proyecto + horas + próximos hitos) | §5, §6 | Hoy el cliente se entera solo si alguien le escribe. |
| 14 | **Conciliación de pagos**: detectar pagos sin cotización (`quote_id` es nullable) y pagos que exceden el saldo | §4 | Requiere revisión manual constante. |
| 15 | **Auditoría con historial por entidad y exportación CSV** | §13 | Hoy reconstruir un caso obliga a buscar en toda la bitácora. |

### 14.3 Luego — habilitadores de fondo (proyecto, > 3 semanas)

| # | Automatización | Módulo | Por qué |
| --- | --- | --- | --- |
| 16 | **`SoftDeletes` + restauración** en entidades de negocio | Todos | Hoy un borrado es físico; la bitácora no permite recuperar. |
| 17 | **Portal del cliente** (estado de cotización, pagos, avance y entregables en un solo lugar) | §2–§5 | Elimina buena parte del seguimiento manual por correo/WhatsApp. |
| 18 | **Notificaciones unificadas** (una capa de avisos con plantillas, preferencias y bitácora de envíos) | §0 | Cada módulo hoy manda correo por su cuenta; no hay registro de qué se envió. |
| 19 | **Reportes programados** (ingresos, deuda, ocupación de horas, ventas TPSP) por correo | §11 | Los números se arman a mano cada mes. |
| 20 | **Control de calidad / merma en producción** y valuación de inventario (costo promedio) | §12 | Sin esto el margen real de TPSP es una estimación. |

### 14.4 Regla de decisión

1. Si el hueco **toca dinero** (cobranza, deuda, inventario, renovaciones) → va a
   §14.1 aunque el esfuerzo sea medio: es el riesgo que más caro sale.
2. Si el hueco **solo ahorra tiempo** y ya hay una persona haciéndolo bien → se
   puede esperar a §14.2/§14.3.
3. Todo lo que dependa de `SoftDeletes`, del portal o de la capa de notificaciones
   se agenda junto con su habilitador (§14.3), no por separado: son la base de
   los demás puntos.

### 14.5 Cómo se verificó este documento

- Rutas y middleware: `routes/web.php`, `routes/console.php`.
- Automatizaciones: `app/Observers/*`, `app/Services/QuoteBalanceService.php`,
  `app/Console/Commands/*`, `AppServiceProvider::boot()`.
- Entidades y estados: modelos y migraciones de cada módulo.
- Operación (cron, respaldos, monitoreo, roles): [`operacion.md`](./operacion.md).
