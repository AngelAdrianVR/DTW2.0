<?php

namespace App\Observers;

use App\Models\ActivityLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Guarda en `activity_logs` cada alta, edición y borrado de los modelos
 * sensibles, con el usuario, la IP y el detalle de los campos que cambiaron.
 *
 * Se registra en AppServiceProvider para Client, ClientPayment, Project,
 * Quote, Task y User.
 */
class AuditObserver
{
    /**
     * Nunca se guardan credenciales ni datos de sesión en la bitácora.
     *
     * @var array<int, string>
     */
    private const HIDDEN_ATTRIBUTES = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'last_login_at',
        'created_at',
        'updated_at',
    ];

    public function created(Model $model): void
    {
        $this->log($model, ActivityLog::ACTION_CREATED, $this->visibleAttributes($model->getAttributes()));
    }

    public function updated(Model $model): void
    {
        $changes = [];

        foreach ($model->getChanges() as $field => $newValue) {
            if ($this->isHidden($field)) {
                continue;
            }

            $changes[$field] = [
                'old' => $model->getOriginal($field),
                'new' => $newValue,
            ];
        }

        // Un `touch()` o un guardado sin cambios reales no ensucia la bitácora.
        if ($changes === []) {
            return;
        }

        $this->log($model, ActivityLog::ACTION_UPDATED, $changes);
    }

    public function deleted(Model $model): void
    {
        $this->log($model, ActivityLog::ACTION_DELETED, $this->visibleAttributes($model->getOriginal()));
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function log(Model $model, string $action, array $changes): void
    {
        ActivityLog::create([
            'user_id' => Auth::id(),
            'action' => $action,
            'auditable_type' => $model::class,
            'auditable_id' => $model->getKey(),
            'description' => $this->describe($model),
            'changes' => $changes,
            'ip_address' => $this->ipAddress(),
            'user_agent' => $this->userAgent(),
            'created_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function visibleAttributes(array $attributes): array
    {
        return array_filter(
            $attributes,
            fn (string $field) => ! $this->isHidden($field),
            ARRAY_FILTER_USE_KEY,
        );
    }

    private function isHidden(string $field): bool
    {
        return in_array($field, self::HIDDEN_ATTRIBUTES, true);
    }

    private function describe(Model $model): string
    {
        $label = ActivityLog::labelFor($model::class);

        $name = $model->getAttribute('name')
            ?? $model->getAttribute('title')
            ?? $model->getAttribute('quote_code');

        return $name ? mb_substr("{$label} «{$name}»", 0, 255) : $label;
    }

    private function ipAddress(): ?string
    {
        return app()->runningInConsole() ? null : request()->ip();
    }

    private function userAgent(): ?string
    {
        if (app()->runningInConsole()) {
            return null;
        }

        return mb_substr((string) request()->userAgent(), 0, 255);
    }
}
