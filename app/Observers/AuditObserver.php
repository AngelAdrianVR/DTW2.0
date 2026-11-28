<?php

namespace App\Observers;

use App\Models\ActivityLog;
use App\Models\HostingPayment;
use App\Models\tpspInventoryMovement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Guarda en `activity_logs` cada alta, edición y borrado de los modelos
 * sensibles, con el usuario, la IP y el detalle de los campos que cambiaron.
 *
 * Se registra en AppServiceProvider para clientes, dinero (pagos, cotizaciones),
 * proyectos y tareas, usuarios, hostings, inventario y contenido público.
 */
class AuditObserver
{
    /**
     * Campos que se ignoran por completo: nunca aportan nada a la bitácora.
     *
     * @var array<int, string>
     */
    private const IGNORED_ATTRIBUTES = [
        'remember_token',
        'last_login_at',
        'created_at',
        'updated_at',
        // Duplicados: la propia fila de la bitácora ya guarda su IP y su
        // user-agent, así que no se repiten dentro de `changes`.
        'ip_address',
        'user_agent',
    ];

    /**
     * Campos secretos: se registra **que** cambiaron, jamás el valor.
     *
     * @var array<int, string>
     */
    private const SECRET_ATTRIBUTES = [
        'password',
        // Credenciales de hosting (F2-2): el valor va cifrado en la tabla y
        // aquí sólo queda la constancia de que se rotó.
        'support_credentials',
        'support_password',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /** Texto con el que se sustituye un secreto en el detalle. */
    private const REDACTED = '••••';

    public function created(Model $model): void
    {
        $this->log($model, ActivityLog::ACTION_CREATED, $this->visibleAttributes($model->getAttributes()));
    }

    public function updated(Model $model): void
    {
        $changes = [];

        foreach ($model->getChanges() as $field => $newValue) {
            if ($this->isIgnored($field)) {
                continue;
            }

            if ($this->isSecret($field)) {
                // Saber quién rotó una contraseña y cuándo es justo lo que se
                // busca en una auditoría; el valor no se guarda nunca.
                $changes[$field] = ['old' => self::REDACTED, 'new' => self::REDACTED];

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
            fn (string $field) => ! $this->isIgnored($field) && ! $this->isSecret($field),
            ARRAY_FILTER_USE_KEY,
        );
    }

    private function isIgnored(string $field): bool
    {
        return in_array($field, self::IGNORED_ATTRIBUTES, true);
    }

    private function isSecret(string $field): bool
    {
        return in_array($field, self::SECRET_ATTRIBUTES, true);
    }

    private function describe(Model $model): string
    {
        $label = ActivityLog::labelFor($model::class);
        $name = $this->displayName($model);

        return $name ? mb_substr("{$label} «{$name}»", 0, 255) : $label;
    }

    /**
     * Nombre legible del registro. No siempre hay `name`: el contenido público
     * guarda el título en español, el hosting no tiene nombre propio y los
     * movimientos de inventario se identifican por tipo y cantidad.
     */
    private function displayName(Model $model): ?string
    {
        if ($model instanceof tpspInventoryMovement) {
            $type = trim((string) $model->getAttribute('type'));

            return $type === '' ? null : $type.' ×'.(int) $model->getAttribute('quantity');
        }

        if ($model instanceof HostingPayment) {
            $amount = $model->getAttribute('amount');

            return $amount === null ? null : '$'.number_format((float) $amount, 2);
        }

        foreach (['name', 'title', 'quote_code', 'spanish_title', 'service_provider', 'slug'] as $field) {
            $value = $model->getAttribute($field);

            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return null;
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
