<?php

use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\EventController as AdminEventController;
use App\Http\Controllers\Admin\EventRegistrationController as AdminEventRegistrationController;
use App\Http\Controllers\Admin\EventWinnerController as AdminEventWinnerController;
use App\Http\Controllers\Admin\VisitAnalyticsController;
use App\Http\Controllers\BankAccountController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ClientPaymentController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EventRegistrationController;
use App\Http\Controllers\GeneralSettingsController;
use App\Http\Controllers\HostingClientController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\LanguageController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PomodoroController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\PublicQuoteController;
use App\Http\Controllers\QuoteController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TpspDashboardController;
use App\Http\Controllers\TpspInventoryMovementController;
use App\Http\Controllers\TpspKitComponentController;
use App\Http\Controllers\TpspProductController;
use App\Http\Controllers\TpspProductionOrderController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WebContentController;
use App\Models\SiteSetting;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// Portada temática: pantalla de carga de temporada. Al terminar, la propia
// vista navega a /inicio. El tema activo se elige desde el back-office
// (Recursos Web → Estado de carga inicial) y se guarda en `site_settings`.
Route::get('/', fn () => Inertia::render('LandingPage/Splash', [
    'theme' => SiteSetting::splashTheme(),
]))->name('landing.splash');

// ruta principal que muestra la página de inicio ---------------------------------------------
// --------------------------------------------------------------------------------------------
Route::get('/inicio', [LandingController::class, 'index'])->name('landing.index');
Route::get('/landing-projects/{project}', [LandingController::class, 'showProject'])->name('landing-projects.show');

// Proyectos: galería completa de los proyectos desarrollados para clientes.
Route::get('/proyectos', [LandingController::class, 'projects'])->name('landing.projects');

// La galería antes vivía en /soluciones: se conserva el enlace antiguo para
// no romper marcadores ni resultados de buscadores ya indexados.
Route::redirect('/soluciones', '/proyectos', 301);

// Eventos: la edición vigente (con su formulario de registro) y el historial
// de ediciones anteriores con sus ganadores.
Route::get('/eventos', [LandingController::class, 'events'])->name('events.index');
Route::get('/eventos/{event:slug}', [LandingController::class, 'showEvent'])->name('events.show');

// Registro público a un evento. El límite evita que un script llene la lista.
Route::post('/eventos/{event:slug}/registro', [EventRegistrationController::class, 'store'])
    ->middleware('throttle:20,1')
    ->name('events.register');

// Rutas para mostrar los documentos legales
Route::get('/terms-of-service', [LegalController::class, 'showTerms'])->name('terms.show');
Route::get('/privacy-policy', [LegalController::class, 'showPrivacy'])->name('privacy.show');

// Nueva ruta para cambiar el idioma
Route::get('language/{locale}', [LanguageController::class, 'switch'])->name('language.switch');

// Rutas del Dashboard --------------------------------------------------------------------------------------
// ----------------------------------------------------------------------------------------------------------
Route::middleware([
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
});

// Datos que alimentan las gráficas del dashboard: contienen montos, clientes y
// utilidad, por lo que no deben quedar accesibles sin sesión.
Route::get('/dashboard/projects-data', [DashboardController::class, 'getProjectsByStatus'])->middleware('auth')->name('dashboard.projects.data');

Route::get('/dashboard/performance/{user}', [DashboardController::class, 'getWeeklyPerformance'])->middleware('auth')->name('dashboard.performance');
Route::get('/dashboard/financials', [DashboardController::class, 'getFinancialsByYear'])->middleware('auth')->name('dashboard.financials.by-year');
// Nueva ruta para obtener cotizaciones por estado en el KPI
Route::get('/dashboard/quotes-data', [DashboardController::class, 'getQuotesByStatus'])->middleware('auth')->name('dashboard.quotes.data');

// Latido de sesión -----------------------------------------------------------------------------------------
// El panel lo llama periódicamente mientras hay sesión iniciada para renovar
// `last_activity` y la cookie XSRF-TOKEN sin recargar la página. Evita que la
// sesión caduque por inactividad y provoque el error 419 al guardar cambios.
Route::get('/sesion/latido', fn () => response()->noContent())
    ->middleware('auth')
    ->name('session.keep-alive');

// Rutas de Clientes --------------------------------------------------------------------------------------
// ------------------------------------------------------------------------------------------------------------
Route::resource('clients', ClientController::class)->middleware('auth');
Route::post('/clients/{client}/documents', [ClientController::class, 'uploadDocument'])->name('clients.documents.upload')->middleware('auth');
Route::delete('/clients/{client}/documents/{media}', [ClientController::class, 'deleteDocument'])->name('clients.documents.delete')->middleware('auth');

// Rutas de pagos de clientes --------------------------------------------------------------------------------------
// ------------------------------------------------------------------------------------------------------------
Route::resource('client-payments', ClientPaymentController::class)->middleware('auth');

// Rutas de Cotizaciones --------------------------------------------------------------------------------------
// ------------------------------------------------------------------------------------------------------------
Route::resource('quotes', QuoteController::class)->middleware('auth');
Route::put('/quotes/{quote}/status', [QuoteController::class, 'updateStatus'])->name('quotes.updateStatus')->middleware(['auth', 'verified']);
Route::post('/quotes/{quote}/invoices', [QuoteController::class, 'storeInvoice'])->name('quotes.invoices.store')->middleware(['auth']);
Route::delete('/quotes/{quote}/invoices/{media}', [QuoteController::class, 'destroyInvoice'])->name('quotes.invoices.destroy')->middleware(['auth']);
// Respuesta del equipo en el hilo de la cotización (el cliente la ve en el link).
Route::post('/quotes/{quote}/respuestas', [QuoteController::class, 'storeResponse'])->name('quotes.responses.store')->middleware('auth');
// Cotizaciones desde la web (formulario público): se limita la tasa para que un
// script no llene la bandeja de leads. El cambio de fechas es interno.
Route::post('/quote-request', [QuoteController::class, 'handleWebRequest'])->middleware('throttle:10,1')->name('quote.web.request');
Route::put('/quotes/{quote}/dates', [QuoteController::class, 'updateDates'])->middleware('auth')->name('quotes.updateDates');

// Catálogo de cuentas bancarias que se imprimen en las cotizaciones. Se
// administra desde el modal del formulario y responde JSON para no recargar
// la página ni perder lo capturado.
Route::get('/bank-accounts', [BankAccountController::class, 'index'])->name('bank-accounts.index')->middleware('auth');
Route::post('/bank-accounts', [BankAccountController::class, 'store'])->name('bank-accounts.store')->middleware('auth');
Route::put('/bank-accounts/{bankAccount}', [BankAccountController::class, 'update'])->name('bank-accounts.update')->middleware('auth');
Route::delete('/bank-accounts/{bankAccount}', [BankAccountController::class, 'destroy'])->name('bank-accounts.destroy')->middleware('auth');

// Cotización pública (link de WhatsApp) ---------------------------------------------------
// El `public_token` es la credencial: quien tiene el link ve la cotización y
// puede aceptar, rechazar o comentar. Se limita la tasa porque son rutas sin
// sesión; los conceptos aceptados se guardan con su propio candado de estado.
Route::get('/cotizacion/{quote:public_token}', [PublicQuoteController::class, 'show'])->name('quotes.public.show');
Route::post('/cotizacion/{quote:public_token}/aceptar', [PublicQuoteController::class, 'accept'])
    ->middleware('throttle:10,1')->name('quotes.public.accept');
Route::post('/cotizacion/{quote:public_token}/rechazar', [PublicQuoteController::class, 'reject'])
    ->middleware('throttle:10,1')->name('quotes.public.reject');
Route::post('/cotizacion/{quote:public_token}/comentarios', [PublicQuoteController::class, 'comment'])
    ->middleware('throttle:20,1')->name('quotes.public.comment');

// Notificaciones del panel -----------------------------------------------------------------------------------
// La campana del navbar (junto al modo oscuro) consulta el feed, marca leídas y
// borra. No hay vista de notificaciones: al dar clic, el aviso lleva a la cotización.
Route::middleware('auth')->prefix('notificaciones')->name('notifications.')->group(function () {
    Route::get('/', [NotificationController::class, 'feed'])->name('feed');
    Route::post('/leer-todas', [NotificationController::class, 'readAll'])->name('read-all');
    Route::delete('/', [NotificationController::class, 'clear'])->name('clear');
    Route::patch('/{id}', [NotificationController::class, 'read'])->name('read');
    Route::delete('/{id}', [NotificationController::class, 'destroy'])->name('destroy');
});

// Rutas de Proyectos --------------------------------------------------------------------------------------
// ------------------------------------------------------------------------------------------------------------
Route::resource('projects', ProjectController::class)->middleware('auth');
Route::patch('/projects/{project}/update-status', [ProjectController::class, 'updateStatus'])->middleware('auth')->name('projects.updateStatus');

// Rutas para Tareas --------------------------------------------------------------------------------------
// ------------------------------------------------------------------------------------------------------------
// Asistente de tareas: el dock flotante de AppLayout consulta aquí las tareas
// «En proceso» del usuario en cualquier módulo. Responde JSON.
Route::get('/tareas/en-proceso', [TaskController::class, 'active'])->middleware('auth')->name('tasks.active');

// Migración de datos de tareas: convierte `tasks.description` en el checklist
// `task_activities` (equivale a `php artisan tasks:descriptions-to-activities`).
// El servidor no tiene terminal, así que se dispara abriendo esta URL con
// sesión de administrador. Es idempotente (se puede abrir varias veces sin
// duplicar actividades) y registra la migración en `migrations`.
// Con ?dry=1 sólo informa cuántas actividades crearía.
// La URL va en /tareas/... (como /tareas/en-proceso) para no chocar con
// `tasks/{task}` del resource de tasks, que sólo acepta PUT/PATCH/DELETE.
Route::get('/tareas/descripciones-a-actividades', function (\Illuminate\Http\Request $request) {
    $dryRun = $request->boolean('dry');

    $exitCode = Artisan::call(
        'tasks:descriptions-to-activities',
        $dryRun ? ['--dry-run' => true] : []
    );

    // Si el comando terminó bien, la migración queda registrada en
    // `migrations` para que `php artisan migrate` no la vuelva a pedir.
    if (! $dryRun && $exitCode === 0) {
        $migration = '2026_12_19_000100_migrate_task_descriptions_to_activities';

        if (! DB::table('migrations')->where('migration', $migration)->exists()) {
            DB::table('migrations')->insert([
                'migration' => $migration,
                'batch' => (int) DB::table('migrations')->max('batch') + 1,
            ]);
        }
    }

    return response(Artisan::output(), 200)
        ->header('Content-Type', 'text/plain; charset=UTF-8');
})->middleware(['auth', 'admin'])->name('tasks.descriptions-to-activities');

Route::resource('tasks', TaskController::class)->except(['index', 'create', 'edit', 'show'])->middleware('auth');
Route::patch('/tasks/{task}/update-status', [TaskController::class, 'updateStatus'])->middleware('auth')->name('tasks.updateStatus');
Route::patch('/tasks/{task}/activities/{activity}/toggle', [TaskController::class, 'toggleActivity'])->middleware('auth')->name('tasks.activities.toggle');

// Rutas de usuarios --------------------------------------------------------------------------------------
// ------------------------------------------------------------------------------------------------------------
// Solo administradores: crear cuentas o cambiar roles no es trabajo de operación.
Route::resource('users', UserController::class)->middleware(['auth', 'admin']);

// Rutas de hostings --------------------------------------------------------------------------------------
// ------------------------------------------------------------------------------------------------------------
Route::resource('hosting-clients', HostingClientController::class)->middleware('auth');
Route::post('/hosting-clients/{hostingClient}/payments', [HostingClientController::class, 'storePayment'])->middleware('auth')->name('hosting-clients.payments.store');
Route::patch('/hosting-clients/{hostingClient}/status', [HostingClientController::class, 'updateStatus'])->middleware('auth')->name('hosting-clients.status.update');

// Rutas de pomodoro --------------------------------------------------------------------------------------
// ------------------------------------------------------------------------------------------------------------
Route::middleware('auth:sanctum')->prefix('pomodoro')->group(function () {
    Route::get('/settings', [PomodoroController::class, 'getSettings']);
    Route::post('/settings', [PomodoroController::class, 'saveSettings']);
    Route::post('/pause-tasks', [PomodoroController::class, 'pauseActiveTasks']);
    Route::post('/resume-tasks', [PomodoroController::class, 'resumePausedTasks']);
    Route::post('/log-session', [PomodoroController::class, 'logSession']);
});

// Back-office del sitio público: portada, eventos y métricas. Solo
// administradores, porque publicar o romper la web es una decisión de negocio.
Route::middleware(['auth', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    // Configuraciones generales: interruptores que afectan toda la operación
    // (por ahora la firma digital opcional en la aceptación de cotizaciones).
    Route::get('/settings', [GeneralSettingsController::class, 'index'])->name('settings.index');
    Route::put('/settings/quote-signature', [GeneralSettingsController::class, 'updateQuoteSignature'])->name('settings.quoteSignature');

    Route::get('/web-contents', [WebContentController::class, 'index'])->name('webcontents.index');
    Route::put('/splash-theme', [WebContentController::class, 'updateSplashTheme'])->name('webcontents.splashTheme');
    Route::post('/web-contents', [WebContentController::class, 'store'])->name('webcontents.store');
    Route::put('/web-contents/{webContent}', [WebContentController::class, 'update'])->name('webcontents.update');
    Route::post('/web-contents/{webContent}/update-image', [WebContentController::class, 'updateImage'])->name('webcontents.updateImage');
    Route::delete('/web-contents/{webContent}', [WebContentController::class, 'destroy'])->name('webcontents.destroy');
    Route::delete('/media/{media}', [WebContentController::class, 'destroyMedia'])->name('media.destroy');

    // Eventos: CRUD, publicación, participantes y ganadores.
    Route::patch('/events/{event}/publish', [AdminEventController::class, 'togglePublish'])->name('events.publish');
    Route::delete('/events/{event}/registrations/{registration}', [AdminEventRegistrationController::class, 'destroy'])->name('events.registrations.destroy');
    Route::post('/events/{event}/winners', [AdminEventWinnerController::class, 'store'])->name('events.winners.store');
    Route::put('/events/{event}/winners/{winner}', [AdminEventWinnerController::class, 'update'])->name('events.winners.update');
    Route::delete('/events/{event}/winners/{winner}', [AdminEventWinnerController::class, 'destroy'])->name('events.winners.destroy');
    Route::resource('events', AdminEventController::class);

    // Métricas de visitas del sitio público.
    Route::get('/visits', [VisitAnalyticsController::class, 'index'])->name('visits.index');
    Route::get('/visits/data', [VisitAnalyticsController::class, 'data'])->name('visits.data');

    // Bitácora: quién creó, cambió o borró clientes, montos, hostings,
    // inventario, contenido público y usuarios.
    Route::get('/audit', [AuditLogController::class, 'index'])->name('audit.index');
});

// --- INICIO: Rutas del Módulo de Producción (TPSP) ---
Route::middleware([
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
])->prefix('tpsp')->name('tpsp.')->group(function () {

    // --- RUTA NUEVA PARA MOSTRAR LA VISTA INDEX ---
    // Esta es la ruta que carga tu TpspIndex.vue
    Route::get('/', [TpspDashboardController::class, 'index'])->name('index');

    // Atajo de inventario para órdenes de producción:
    // 1) requirements: cuánto material pide el kit vs. el stock actual (aviso automático).
    // 2) supply: registra la entrada de material sin salir del modal de la orden.
    // Van antes del resource de products para que no las capture products.show.
    Route::get('products/{product}/requirements', [TpspProductController::class, 'requirements'])
        ->name('products.requirements');

    Route::post('inventory/supply', [TpspProductController::class, 'supply'])
        ->name('inventory.supply');

    // CRUD de Productos (Materiales y Kits)
    // /produccion/products
    // Los productos se crean y editan desde modales en Tpsp/ProductsTab.vue,
    // por lo que no existen acciones create/edit en el controlador.
    Route::resource('products', TpspProductController::class)->except(['create', 'edit']);

    // Rutas para administrar los componentes de un Kit (Producto anidado)
    // /produccion/products/{product}/components/...
    // Los componentes se administran desde modales, sin vistas create/edit/show.
    Route::resource('products.components', TpspKitComponentController::class)
        ->shallow() // Optimiza rutas, ej: /produccion/components/{component}/edit
        ->except(['create', 'edit', 'show']);

    // CRUD de Órdenes de Producción (Tarjetas)
    // /produccion/production-orders
    // Se listan y editan en Tpsp/ProductionOrdersTab.vue (axios + modales).
    Route::resource('production-orders', TpspProductionOrderController::class)
        ->except(['create', 'edit', 'show']);

    // Ruta para actualizar el estado de una orden
    Route::patch('production-orders/{order}/status', [TpspProductionOrderController::class, 'updateStatus'])
        ->name('production-orders.updateStatus');

    // Ruta para agregar progreso (Entrada_Produccion)
    Route::post('production-orders/{order}/add-progress', [TpspProductionOrderController::class, 'addProgress'])
        ->name('production-orders.addProgress');

    // Ruta para entregar (Venta y Completar)
    Route::post('production-orders/{order}/deliver', [TpspProductionOrderController::class, 'deliverOrder'])
        ->name('production-orders.deliver');

    // ¡CORRECCIÓN AQUÍ! Se quitó el /tpsp inicial porque el prefix ya lo agrega
    Route::get('production-orders/{id}/deliveries', [TpspProductionOrderController::class, 'deliveries'])
        ->name('production-orders.deliveries');

    // Resumen completo de una orden (avance + entregas + desglose de abonos).
    // Lo consume el modal único "Gestionar orden".
    Route::get('production-orders/{order}/summary', [TpspProductionOrderController::class, 'summary'])
        ->name('production-orders.summary');

    // Entregas ya registradas: se pueden corregir o eliminar desde la bitácora
    // del modal "Gestionar orden" (recalcula stock, totales y estado).
    Route::put('production-orders/deliveries/{delivery}', [TpspProductionOrderController::class, 'updateDelivery'])
        ->name('production-orders.deliveries.update');

    Route::delete('production-orders/deliveries/{delivery}', [TpspProductionOrderController::class, 'destroyDelivery'])
        ->name('production-orders.deliveries.destroy');

    // Abonos por entrega: se pueden registrar varios, editar o eliminar si hubo un error.
    Route::post('production-orders/deliveries/{delivery}/payments', [TpspProductionOrderController::class, 'storePayment'])
        ->name('production-orders.payments.store');

    Route::put('production-orders/deliveries/{delivery}/payments/{payment}', [TpspProductionOrderController::class, 'updatePayment'])
        ->name('production-orders.payments.update');

    Route::delete('production-orders/deliveries/{delivery}/payments/{payment}', [TpspProductionOrderController::class, 'destroyPayment'])
        ->name('production-orders.payments.destroy');

    // Log de Movimientos de Inventario (Solo ver y crear ajustes)
    // /produccion/inventory-movements
    // index y store se consumen vía axios desde Tpsp/MovementsTab.vue.
    Route::resource('inventory-movements', TpspInventoryMovementController::class)
        ->only(['index', 'store']);

    // --- NUEVA RUTA PARA DATOS FINANCIEROS ---
    Route::get('/financials', [TpspDashboardController::class, 'getFinancials'])
        ->name('financials');

});

// --- AÑADIDO: Nuevas rutas públicas ---
// Ruta para la página pública principal de inventario
Route::get('/public/inventario', [TpspDashboardController::class, 'publicInventory'])
    ->name('tpsp.public.inventory');

// Ruta para que el componente Vue filtre y cargue los movimientos de venta
Route::get('/public-sales-movements', [TpspInventoryMovementController::class, 'publicSalesHistory'])
    ->name('tpsp.public.sales-history');
// Endpoints de back-office del módulo TPSP. Vivian fuera del grupo protegido
// (sin autenticación) bajo un comentario de "rutas públicas", pero los consumen
// Tpsp/ProductsTab.vue y TPSP/StockAdjustmentModal.vue siempre desde el
// back-office. Las rutas realmente públicas son /public/inventario y
// /public-sales-movements.
Route::middleware([
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
])->group(function () {
    // Endpoint legado de cobro directo sobre `amount_paid`. El flujo actual usa
    // production-orders/deliveries/{delivery}/payments (bitácora de abonos); se
    // conserva para no romper integraciones que ya lo llamaban.
    Route::put('/tpsp/production-orders/deliveries/{deliveryId}/pay', [TpspProductionOrderController::class, 'updateDeliveryPayment'])
        ->name('tpsp.production-orders.deliveries.pay');

    Route::post('/tpsp/products/{product}/adjust-stock', [TpspProductController::class, 'adjustStock'])
        ->name('tpsp.products.adjust-stock');

    Route::get('/tpsp/products/{product}/movements', [TpspProductController::class, 'movements'])
        ->name('tpsp.products.movements');
});

// // Historial público de órdenes de producción terminadas
// Route::get('/produccion/historial', [TpspProductionOrderController::class, 'publicHistory'])
//      ->name('produccion.public-history');
// // --- FIN: Rutas del Módulo de Producción (TPSP) ---

// Ruta temporal para previsualizar la página de error 419
Route::get('/test-419', function () {
    return \Inertia\Inertia::render('Errors/419');
})->middleware('web'); // Asegúrate de que use el middleware web para cargar Inertia correctamente
