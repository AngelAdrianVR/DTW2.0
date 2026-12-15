<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class Quote extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia;

    protected $fillable = [
        'client_id',
        'user_id',
        'project_id',
        'quote_code',
        'public_token',
        'title',
        'description',
        'amount',
        'accepted_subtotal',
        'amount_usd',
        'currency',
        'status',
        'origin',
        'valid_until',
        'work_days',
        'percentage_discount',
        'payment_type',
        'show_process',
        'show_benefits',
        'show_bank_info',
        'bank_account_id',
        'show_tax_breakdown',
        'show_item_quantities',
        'budgeted_hours',
        'needs_invoice',
        'isr_retention',
        'aplica_retencion',
        'sent_at',
        'accepted_at',
        'rejected_at',
        'paid_at',
        'viewed_at',
        'views_count',
        'client_name',
        'client_email',
        'client_phone',
        'company',
        'industry',
        'employees',
        'calculator_payload',
        'locale',
    ];

    /**
     * Moneda por defecto y desglose de cantidades visible. Las cotizaciones
     * nuevas sin moneda explícita siguen siendo en pesos, igual que antes de
     * existir la columna, y las que no mandan `show_item_quantities` conservan
     * el documento con cantidad × precio unitario.
     */
    protected $attributes = [
        'currency' => 'MXN',
        'show_item_quantities' => true,
    ];

    protected $casts = [
        'valid_until' => 'date',
        'budgeted_hours' => 'integer',
        'calculator_payload' => 'array',
        'show_process' => 'boolean',
        'show_benefits' => 'boolean',
        'show_bank_info' => 'boolean',
        'show_tax_breakdown' => 'boolean',
        'show_item_quantities' => 'boolean',
        'needs_invoice' => 'boolean',
        'amount' => 'float',
        'accepted_subtotal' => 'float',
        'amount_usd' => 'float',
        'isr_retention' => 'float',
        'aplica_retencion' => 'boolean',
        'sent_at' => 'datetime',
        'accepted_at' => 'datetime',
        'rejected_at' => 'datetime',
        'paid_at' => 'datetime',
        'viewed_at' => 'datetime',
        'views_count' => 'integer',
    ];

    protected static function booted(): void
    {
        // Todo presupuesto nace con link público: el admin sólo lo comparte.
        static::creating(function (Quote $quote) {
            if (blank($quote->public_token)) {
                $quote->public_token = \Illuminate\Support\Str::random(48);
            }
        });

        static::updated(function (Quote $quote) {
            if ($quote->wasChanged('status') && $quote->status === 'Aceptado') {
                $client = $quote->client;
                if ($client && $client->status === 'Prospecto') {
                    $client->status = 'Cliente';
                    $client->save();
                }

            }
        });
    }

    protected $appends = ['subtotal', 'final_amount', 'public_url'];

    /**
     * Base contractual: lo aceptado si ya hay aceptación, si no lo cotizado.
     * Es la cifra contra la que se cobra y se calcula el saldo.
     */
    public function contractBase(): float
    {
        if ($this->accepted_subtotal !== null) {
            return (float) $this->accepted_subtotal;
        }

        return (float) ($this->amount ?? 0);
    }

    /**
     * Total cotizado (sin importar qué aceptó el cliente).
     */
    public function quotedBase(): float
    {
        return (float) ($this->amount ?? 0);
    }

    /**
     * Subtotal contractual: base después del descuento, antes de IVA e ISR.
     */
    public function getSubtotalAttribute(): float
    {
        return $this->subtotalFor($this->contractBase());
    }

    public function getFinalAmountAttribute(): float
    {
        return $this->finalAmountFor($this->contractBase());
    }

    /**
     * Total cotizado con IVA y retención, para comparar contra lo aceptado.
     */
    public function getQuotedFinalAmountAttribute(): float
    {
        return $this->finalAmountFor($this->quotedBase());
    }

    /**
     * Total de lo aceptado con IVA y retención. Null si no hay aceptación.
     */
    public function getAcceptedFinalAmountAttribute(): ?float
    {
        if ($this->accepted_subtotal === null) {
            return null;
        }

        return $this->finalAmountFor((float) $this->accepted_subtotal);
    }

    public function subtotalFor(float $base): float
    {
        $discount = (float) ($this->percentage_discount ?? 0);

        if ($discount > 0) {
            $base = $base - ($base * ($discount / 100));
        }

        return round($base, 2);
    }

    public function finalAmountFor(float $base): float
    {
        $amount = $this->subtotalFor($base);

        // IVA interno (16%) si requiere factura
        if ($this->needs_invoice) {
            $amount = $amount * 1.16;
        }

        // Retención ISR 1.25% (RESICO) — solo si la bandera aplica_retencion está activa
        // (protege el historial financiero de cotizaciones anteriores al cambio fiscal)
        $isrRetention = (float) ($this->isr_retention ?? 0);
        if ($this->aplica_retencion && $isrRetention > 0) {
            $amount = $amount - $isrRetention;
        }

        return round($amount, 2);
    }

    /**
     * ¿La cotización se cobra por conceptos con precio?
     */
    public function hasItemPricing(): bool
    {
        if ($this->relationLoaded('items')) {
            return $this->items->contains(fn (QuoteItem $item) => $item->unit_price !== null);
        }

        return $this->items()->whereNotNull('unit_price')->exists();
    }

    /**
     * Teléfono para WhatsApp: primero el del prospecto, luego el del contacto.
     */
    public function whatsappPhone(): ?string
    {
        $phone = trim((string) ($this->client_phone ?? ''));

        if ($phone !== '') {
            return $phone;
        }

        $contact = $this->client?->contacts()->whereNotNull('phone')->orderBy('id')->first();

        return $contact?->phone;
    }

    public function getPublicUrlAttribute(): ?string
    {
        if (blank($this->public_token)) {
            return null;
        }

        return route('quotes.public.show', $this->public_token);
    }

    /**
     * El cliente todavía puede aceptar o rechazar desde el link público.
     */
    public function isDecidable(): bool
    {
        if (! in_array($this->status, ['Pendiente', 'Enviado', 'Rechazado'], true)) {
            return false;
        }

        if ($this->valid_until === null) {
            return true;
        }

        return $this->valid_until->endOfDay()->isFuture();
    }

    public function items(): HasMany
    {
        return $this->hasMany(QuoteItem::class)->orderBy('sort_order');
    }

    public function responses(): HasMany
    {
        return $this->hasMany(QuoteResponse::class)->latest();
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * Cuenta bancaria que se imprime cuando `show_bank_info` está activo.
     */
    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function project(): HasOne
    {
        return $this->hasOne(Project::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(ClientPayment::class);
    }

    public function getBalanceAttribute(): float
    {
        $totalPaid = $this->payments()->sum('amount');

        return (float) $this->getFinalAmountAttribute() - (float) $totalPaid;
    }
}
