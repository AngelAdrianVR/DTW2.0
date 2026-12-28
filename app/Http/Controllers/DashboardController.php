<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Admin\VisitAnalyticsController;
use App\Models\Client;
use App\Models\ClientPayment;
use App\Models\HostingClient;
use App\Models\HostingPayment;
use App\Models\Project;
use App\Models\Quote;
use App\Models\TimeLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        // --- KPI de Cotizaciones ---
        $quoteStatusCounts = Quote::query()
            ->select('status', DB::raw('count(*) as count'))
            ->groupBy('status')
            ->pluck('count', 'status')
            ->all();

        // --- KPI de Clientes ---
        // Se actualizó la consulta para incluir el IVA en la deuda si la cotización lo requiere
        $totalOwedPerClient = DB::table('quotes')
            ->select('client_id', DB::raw('SUM(
                (COALESCE(accepted_subtotal, amount) * (1 - COALESCE(percentage_discount, 0) / 100.0)) * (CASE WHEN needs_invoice = 1 THEN 1.16 ELSE 1 END)
            ) as total_owed'))
            ->whereIn('status', ['Aceptado', 'Pagado'])
            ->groupBy('client_id');

        $totalPaidPerClient = DB::table('client_payments')
            ->select('client_id', DB::raw('SUM(amount) as total_paid'))
            ->groupBy('client_id');

        $clientsWithDebt = DB::table('clients')
            ->select('clients.id', 'clients.name', DB::raw('COALESCE(owed.total_owed, 0) - COALESCE(paid.total_paid, 0) as debt'))
            ->leftJoinSub($totalOwedPerClient, 'owed', 'clients.id', '=', 'owed.client_id')
            ->leftJoinSub($totalPaidPerClient, 'paid', 'clients.id', '=', 'paid.client_id')
            ->having('debt', '>', 0.01)
            ->orderBy('debt', 'desc')
            ->get();

        // --- KPI de Proyectos y Hostings ---
        $projectsCount = Project::count();

        $projectsStats = Project::select('status', DB::raw('count(*) as count'))
            ->groupBy('status')
            ->pluck('count', 'status')
            ->all();

        $hostingsCount = HostingClient::count();
        $clientsCount = Client::count();

        // --- Hostings: Próximos pagos del mes actual ---
        $currentMonth = Carbon::now()->month;
        $currentYear = Carbon::now()->year;

        $upcomingHostings = HostingClient::with('client:id,name')
            ->where('status', 'Activo')
            ->whereMonth('next_payment_date', $currentMonth)
            ->whereYear('next_payment_date', $currentYear)
            ->orderBy('next_payment_date', 'asc')
            ->get()
            ->map(function ($h) {
                return [
                    'id' => $h->id,
                    'client_name' => $h->client ? $h->client->name : 'Sin Cliente',
                    'date' => $h->next_payment_date ? Carbon::parse($h->next_payment_date)->format('Y-m-d') : null,
                    'amount' => $h->payment_amount,
                ];
            });

        // --- Hostings: renovaciones que necesitan atención (F2-3) ---
        // Mismo criterio que `hosting:renewals`: sólo servicios internos y
        // activos. Un hosting externo no se cobra y uno suspendido ya se decidió.
        $renewalDays = (int) config('ops.hosting_renewals_days', 7);
        $renewalScope = fn () => HostingClient::query()
            ->where('hosting_type', 'Interno')
            ->where('status', 'Activo')
            ->whereNotNull('next_payment_date');

        $hostingsOverdue = $renewalScope()
            ->where('next_payment_date', '<', now()->toDateString())
            ->count();

        $hostingsDueSoon = $renewalScope()
            ->whereBetween('next_payment_date', [
                now()->toDateString(),
                now()->addDays($renewalDays)->toDateString(),
            ])
            ->count();

        // --- KPI de Desempeño ---
        $users = User::with('assignedTasks')->get();
        $performanceData = $users->map(function ($user) {
            $totalMinutes = $user->assignedTasks->sum('total_invested_minutes');

            $hours = floor($totalMinutes / 60);
            $minutes = $totalMinutes % 60;
            $tasks = $user->assignedTasks;

            return [
                'id' => $user->id,
                'name' => $user->name,
                'total_hours_formatted' => sprintf('%dhrs %dmin', $hours, $minutes),
                'last_login_at' => $user->last_login_at ? $user->last_login_at->format('j M, Y, g:i A') : 'N/A',
                'is_active' => $tasks->where('status', 'En proceso')->count() > 0,
                'stats' => [
                    'completed' => $tasks->where('status', 'Completada')->count(),
                    'in_progress' => $tasks->where('status', 'En proceso')->count(),
                    'in_progress_details' => $tasks->where('status', 'En proceso')->map(function ($t) {
                        return [
                            'id' => $t->id,
                            'title' => $t->title,
                            'project_id' => $t->project_id,
                        ];
                    })->values(),
                    'pending' => $tasks->whereIn('status', ['Pendiente', 'Por hacer'])->count(),
                    'pending_details' => $tasks->whereIn('status', ['Pendiente', 'Por hacer'])
                        ->map(function ($t) {
                            return [
                                'id' => $t->id,
                                'title' => $t->title,
                                'project_id' => $t->project_id,
                            ];
                        })->values(),
                ],
            ];
        });

        // --- KPI Financieros y Gráfica de Ingresos ---

        // Calcular Utilidad e IVA desglosado
        $acceptedAndPaidQuotes = Quote::whereIn('status', ['Aceptado', 'Pagado'])->get();
        $totalInvoiced = 0;
        $totalIva = 0;
        $totalUtility = 0;

        foreach ($acceptedAndPaidQuotes as $quote) {
            // Se factura lo aceptado, no lo cotizado: si el cliente dejó fuera
            // servicios, la utilidad y el IVA deben reflejar el monto real.
            $amount = $quote->contractBase();
            $discount = (float) ($quote->percentage_discount ?? 0);

            if ($discount > 0) {
                $amount = $amount - ($amount * ($discount / 100));
            }

            if ($quote->needs_invoice) {
                $iva = $amount * 0.16;
                $finalAmount = $amount + $iva;

                $totalInvoiced += $finalAmount;
                $totalIva += $iva;
                $totalUtility += $amount;
            } else {
                $totalInvoiced += $amount;
                $totalUtility += $amount;
            }
        }

        // Se actualizó la consulta para incluir el IVA en el total por cliente
        $invoicedPerClient = Quote::query()
            ->join('clients', 'quotes.client_id', '=', 'clients.id')
            ->whereIn('quotes.status', ['Aceptado', 'Pagado'])
            ->select(
                'clients.name',
                DB::raw('SUM(
                    (COALESCE(quotes.accepted_subtotal, quotes.amount) * (1 - COALESCE(quotes.percentage_discount, 0) / 100.0)) * (CASE WHEN quotes.needs_invoice = 1 THEN 1.16 ELSE 1 END)
                ) as total')
            )
            ->groupBy('clients.name')
            ->orderBy('total', 'desc')
            ->get();

        $clientPaymentsByMonth = ClientPayment::query()
            ->select(DB::raw('MONTH(payment_date) as month'), DB::raw('SUM(amount) as total'))
            ->whereYear('payment_date', $currentYear)
            ->groupBy('month')
            ->pluck('total', 'month');

        $hostingPaymentsByMonth = HostingPayment::query()
            ->select(DB::raw('MONTH(payment_date) as month'), DB::raw('SUM(amount) as total'))
            ->whereYear('payment_date', $currentYear)
            ->groupBy('month')
            ->pluck('total', 'month');

        $clientPaymentsData = [];
        $hostingPaymentsData = [];
        $monthLabels = [];

        for ($month = 1; $month <= 12; $month++) {
            $monthLabels[] = ucfirst(Carbon::create()->month($month)->locale('es')->shortMonthName);
            $clientPaymentsData[] = $clientPaymentsByMonth->get($month, 0);
            $hostingPaymentsData[] = $hostingPaymentsByMonth->get($month, 0);
        }

        $incomeChartData = [
            'labels' => $monthLabels,
            'datasets' => [
                [
                    'label' => 'Pagos de Proyectos',
                    'data' => $clientPaymentsData,
                    'backgroundColor' => 'rgba(59, 130, 246, 0.2)',
                    'borderColor' => 'rgb(59, 130, 246)',
                ],
                [
                    'label' => 'Pagos de Hosting',
                    'data' => $hostingPaymentsData,
                    'backgroundColor' => 'rgba(16, 185, 129, 0.2)',
                    'borderColor' => 'rgb(16, 185, 129)',
                ],
            ],
        ];

        // El dashboard puede mostrar dos vistas: el resumen (por defecto) o las
        // métricas de visitas del sitio público. Las métricas reutilizan el
        // mismo payload que /admin/visits y solo se calculan cuando la pestaña
        // está activa y el usuario es administrador.
        $activeTab = $request->query('tab') === 'visits' && $request->user()?->isAdmin()
            ? 'visits'
            : 'dashboard';

        return Inertia::render('Dashboard/Index', [
            'activeTab' => $activeTab,
            'visits' => $activeTab === 'visits'
                ? app(VisitAnalyticsController::class)->payload($request)
                : null,
            'kpis' => [
                'quotes' => [
                    'total' => array_sum($quoteStatusCounts),
                    'paid' => $quoteStatusCounts['Pagado'] ?? 0,
                    'accepted' => $quoteStatusCounts['Aceptado'] ?? 0,
                    'rejected' => $quoteStatusCounts['Rechazado'] ?? 0,
                    'pending' => $quoteStatusCounts['Pendiente'] ?? 0,
                    'sent' => $quoteStatusCounts['Enviado'] ?? 0,
                ],
                'clients' => [
                    'total' => $clientsCount,
                    'with_debt' => $clientsWithDebt,
                    'total_invoiced' => $totalInvoiced,
                    'total_iva' => $totalIva,           // Enviar total de IVA al Frontend
                    'total_utility' => $totalUtility,   // Enviar la utilidad neta al Frontend
                    'invoiced_per_client' => $invoicedPerClient,
                ],
                'projects' => [
                    'total' => $projectsCount,
                    'en_proceso' => $projectsStats['En proceso'] ?? 0,
                    'pendientes' => $projectsStats['Pendiente'] ?? 0,
                    'completados' => $projectsStats['Completado'] ?? 0,
                    'pausados' => $projectsStats['Pausado'] ?? 0,
                    'cancelados' => $projectsStats['Cancelado'] ?? 0,
                ],
                'hostings' => [
                    'total' => $hostingsCount,
                    'upcoming' => $upcomingHostings,
                    'current_month_name' => Carbon::now()->locale('es')->monthName,
                    'renewals' => [
                        'overdue' => $hostingsOverdue,
                        'due_soon' => $hostingsDueSoon,
                        'days' => $renewalDays,
                    ],
                ],
                'performance' => $performanceData,
                'financials' => [
                    'income_chart' => $incomeChartData,
                ],
            ],
        ]);
    }

    public function getFinancialsByYear(Request $request)
    {
        $validated = $request->validate([
            'year' => 'required|integer|min:2020|max:'.(Carbon::now()->year + 1),
        ]);

        $financials = $this->getFinancialDataForYear($validated['year']);

        return response()->json($financials);
    }

    private function getFinancialDataForYear(int $year)
    {
        $clientPaymentsByMonth = ClientPayment::query()
            ->select(DB::raw('MONTH(payment_date) as month'), DB::raw('SUM(amount) as total'))
            ->whereYear('payment_date', $year)
            ->groupBy('month')
            ->pluck('total', 'month');

        $hostingPaymentsByMonth = HostingPayment::query()
            ->select(DB::raw('MONTH(payment_date) as month'), DB::raw('SUM(amount) as total'))
            ->whereYear('payment_date', $year)
            ->groupBy('month')
            ->pluck('total', 'month');

        $clientPaymentsData = [];
        $hostingPaymentsData = [];
        $monthLabels = [];

        for ($month = 1; $month <= 12; $month++) {
            $monthLabels[] = ucfirst(Carbon::create()->month($month)->locale('es')->shortMonthName);
            $clientPaymentsData[] = $clientPaymentsByMonth->get($month, 0);
            $hostingPaymentsData[] = $hostingPaymentsByMonth->get($month, 0);
        }

        return [
            'labels' => $monthLabels,
            'datasets' => [
                ['label' => 'Pagos de Proyectos', 'data' => $clientPaymentsData, 'backgroundColor' => 'rgba(59, 130, 246, 0.2)', 'borderColor' => 'rgb(59, 130, 246)'],
                ['label' => 'Pagos de Hosting', 'data' => $hostingPaymentsData, 'backgroundColor' => 'rgba(16, 185, 129, 0.2)', 'borderColor' => 'rgb(16, 185, 129)'],
            ],
        ];
    }

    public function getWeeklyPerformance(Request $request, User $user)
    {
        $request->validate([
            'week' => 'required|string',
        ]);

        [$year, $weekNumber] = sscanf($request->input('week'), '%d-W%d');

        $startDate = Carbon::now()->setISODate($year, $weekNumber)->startOfWeek(Carbon::MONDAY);
        $endDate = $startDate->copy()->endOfWeek(Carbon::SUNDAY);

        $timeLogs = TimeLog::with('task')
            ->where('user_id', $user->id)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->orderBy('created_at', 'asc')
            ->get();

        $totalWeekMinutes = $timeLogs->sum('duration_minutes');

        $logsByDay = $timeLogs->groupBy(function ($log) {
            return Carbon::parse($log->created_at)->format('Y-m-d');
        });

        $formattedLogs = [];
        $currentDate = $startDate->copy();

        for ($i = 0; $i < 7; $i++) {
            $dateKey = $currentDate->format('Y-m-d');
            $dayName = $currentDate->format('l,'); // Monday, Tuesday, etc.
            $dateFormatted = $currentDate->format('d'); // Ej: 23/02/26

            $dayLogs = $logsByDay->get($dateKey, collect());
            $totalDayMinutes = $dayLogs->sum('duration_minutes');

            $activities = 'Sin actividades registradas';
            if (! $dayLogs->isEmpty()) {
                $logsByTask = $dayLogs->groupBy('task_id');

                $activityStrings = $logsByTask->map(function ($taskLogs) {
                    $totalTaskMinutes = $taskLogs->sum('duration_minutes');
                    $taskTitle = $taskLogs->first()->task->title ?? 'Tarea eliminada';
                    $hours = floor($totalTaskMinutes / 60);
                    $minutes = $totalTaskMinutes % 60;

                    return sprintf('• %s - %d hrs %d min', $taskTitle, $hours, $minutes);
                });

                $activities = $activityStrings->implode("\n");
            }

            $formattedLogs[] = [
                'day_name' => $dayName,
                'date' => $dateFormatted,
                'activities' => $activities,
                'total_day_hours_formatted' => sprintf('%d hrs %d min', floor($totalDayMinutes / 60), $totalDayMinutes % 60),
            ];

            $currentDate->addDay();
        }

        // Formateamos las fechas para el paréntesis
        $startDateLabel = $startDate->locale('es')->translatedFormat('d M Y');
        $endDateLabel = $endDate->locale('es')->translatedFormat('d M Y');

        return response()->json([
            'week_data' => $formattedLogs,
            'total_week_hours_formatted' => sprintf('%d hrs %d min', floor($totalWeekMinutes / 60), $totalWeekMinutes % 60),
            'week_label' => "Semana $weekNumber, $year ($startDateLabel al $endDateLabel)",
        ]);
    }

    public function getQuotesByStatus(Request $request)
    {
        $validated = $request->validate([
            'status' => 'required|string',
        ]);

        $quotes = Quote::with('client')
            ->where('status', $validated['status'])
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json($quotes);
    }

    public function getProjectsByStatus(Request $request)
    {
        $validated = $request->validate([
            'status' => 'required|string',
        ]);

        $projects = Project::with('client:id,name')
            ->where('status', $validated['status'])
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json($projects);
    }
}
