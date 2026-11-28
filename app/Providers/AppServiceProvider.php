<?php

namespace App\Providers;

use App\Models\Client;
use App\Models\ClientPayment;
use App\Models\Project;
use App\Models\Quote;
use App\Models\Task;
use App\Models\User;
use App\Observers\AuditObserver;
use App\Observers\ClientPaymentObserver;
use App\Observers\TaskObserver;
use Carbon\Carbon;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Modelos cuyo alta/edición/borrado queda en la bitácora.
     *
     * @var array<int, class-string>
     */
    private const AUDITED_MODELS = [
        Client::class,
        ClientPayment::class,
        Project::class,
        Quote::class,
        Task::class,
        User::class,
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(Login::class, function ($event) {
            $event->user->last_login_at = Carbon::now();
            $event->user->save();
        });
        Task::observe(TaskObserver::class);

        // Sincroniza el estado de la cotización con el saldo real cada vez que
        // se crea, edita o elimina un pago (ver QuoteBalanceService).
        ClientPayment::observe(ClientPaymentObserver::class);

        // Bitácora: quién creó, cambió o borró clientes, montos y usuarios.
        foreach (self::AUDITED_MODELS as $model) {
            $model::observe(AuditObserver::class);
        }
    }
}
