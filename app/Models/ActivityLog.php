<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Bitácora de cambios sobre datos sensibles (ver App\Observers\AuditObserver).
 */
class ActivityLog extends Model
{
    public const ACTION_CREATED = 'created';

    public const ACTION_UPDATED = 'updated';

    public const ACTION_DELETED = 'deleted';

    /** @var array<string, string> */
    public const ACTIONS = [
        self::ACTION_CREATED => 'Creó',
        self::ACTION_UPDATED => 'Editó',
        self::ACTION_DELETED => 'Eliminó',
    ];

    /**
     * Solo lleva `created_at`; el registro no se edita nunca.
     */
    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'action',
        'auditable_type',
        'auditable_id',
        'description',
        'changes',
        'ip_address',
        'user_agent',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'changes' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Nombre corto del modelo afectado (Cliente, Cotización, Pago...).
     */
    public static function labelFor(?string $type): string
    {
        return match ($type) {
            Client::class => 'Cliente',
            Quote::class => 'Cotización',
            ClientPayment::class => 'Pago',
            Project::class => 'Proyecto',
            Task::class => 'Tarea',
            User::class => 'Usuario',
            // F2-8: dinero recurrente, inventario y contenido público.
            HostingClient::class => 'Hosting',
            HostingPayment::class => 'Pago de hosting',
            tpspInventoryMovement::class => 'Inventario',
            Event::class => 'Evento',
            EventRegistration::class => 'Registro a evento',
            WebContent::class => 'Contenido web',
            default => class_basename((string) $type),
        };
    }

    public function getModelLabelAttribute(): string
    {
        return self::labelFor($this->auditable_type);
    }

    public function getActionLabelAttribute(): string
    {
        return self::ACTIONS[$this->action] ?? $this->action;
    }

    /**
     * Cambios legibles: `campo: antes → después`.
     *
     * @return array<int, string>
     */
    public function getChangeSummaryAttribute(): array
    {
        $summary = [];

        // Ojo: `$this->changes` es la propiedad protegida de Eloquent (dirty
        // tracking); el atributo JSON se lee con getAttribute().
        foreach (($this->getAttribute('changes') ?? []) as $field => $values) {
            if (is_array($values)) {
                $before = $this->stringify($values['old'] ?? null);
                $after = $this->stringify($values['new'] ?? null);

                $summary[] = $before === null
                    ? "{$field}: {$after}"
                    : "{$field}: {$before} → {$after}";

                continue;
            }

            $summary[] = "{$field}: ".$this->stringify($values);
        }

        return $summary;
    }

    private function stringify(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? 'sí' : 'no',
            is_array($value) => json_encode($value, JSON_UNESCAPED_UNICODE),
            default => (string) $value,
        };
    }
}
