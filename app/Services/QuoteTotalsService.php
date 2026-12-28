<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Quote;
use App\Models\QuoteItem;
use Illuminate\Support\Collection;

/**
 * Fuente única de verdad del dinero de una cotización.
 *
 * Dos cifras conviven a propósito:
 *
 *  - `amount` (total cotizado): la suma de todos los conceptos con precio.
 *  - `accepted_subtotal` (total aceptado): la suma de los conceptos que el
 *    cliente aceptó. Es la base para cobrar y para calcular el saldo.
 *
 * Mientras nadie haya aceptado, `accepted_subtotal` es NULL y se cobra
 * `amount`, que es el comportamiento de las cotizaciones antiguas y de las
 * que se capturan con un monto global.
 *
 * El total aceptado NO se congela: si el admin edita la cotización después de
 * aceptada (agregar un servicio, corregir un precio), se recalcula con los
 * conceptos marcados y el saldo se mueve con él.
 */
class QuoteTotalsService
{
    public const IVA_RATE = 0.16;

    /** Retención RESICO: 1.25% sobre el subtotal después del descuento. */
    public const ISR_RATE = 0.0125;

    /**
     * ¿Algún concepto tiene precio? Si ninguno lo tiene, la cotización usa
     * monto global y no se toca `amount`.
     */
    public function itemsHavePricing(Collection $items): bool
    {
        return $items->contains(fn (QuoteItem $item) => $item->unit_price !== null);
    }

    /**
     * Suma de los conceptos. Con `$onlySelected` solo cuenta los marcados.
     */
    public function itemsTotal(Collection $items, bool $onlySelected = false): float
    {
        $total = $items->reduce(function (float $carry, QuoteItem $item) use ($onlySelected) {
            if ($onlySelected && ! $item->is_selected) {
                return $carry;
            }

            return $carry + (float) $item->subtotal;
        }, 0.0);

        return round($total, 2);
    }

    /**
     * Reemplaza los conceptos guardados por los del formulario.
     *
     * `included_in` llega como el índice (base 0) del servicio padre dentro de
     * `$rows`; se resuelve en una segunda pasada porque el padre puede estar
     * después del hijo en la lista.
     */
    public function syncItems(Quote $quote, array $rows): void
    {
        $quote->items()->delete();

        $rows = array_values($rows);
        $created = [];
        $order = 1;

        foreach ($rows as $index => $row) {
            $quantity = (float) ($row['quantity'] ?? 1);
            $unitPrice = $row['unit_price'] ?? null;

            $created[$index] = QuoteItem::create([
                'quote_id' => $quote->getKey(),
                'name' => trim((string) ($row['name'] ?? '')),
                'description' => $this->cleanText($row['description'] ?? null),
                'quantity' => round($quantity > 0 ? $quantity : 1, 2),
                'unit_price' => $unitPrice === null || $unitPrice === ''
                    ? null
                    : round(max(0, (float) $unitPrice), 2),
                'is_required' => $this->toBool($row['is_required'] ?? false),
                'is_selected' => array_key_exists('is_selected', $row)
                    ? $this->toBool($row['is_selected'])
                    : true,
                'sort_order' => $order++,
            ]);
        }

        $this->linkIncludedItems($rows, $created);
    }

    /**
     * Resuelve «Incluido en» después de crear los conceptos.
     *
     * Sólo un concepto sin precio puede estar incluido en otro, y el padre debe
     * tener precio (no se encadenan conceptos sin costo). Cualquier referencia
     * inválida se descarta y el concepto queda como «Incluido» genérico.
     *
     * Si el padre queda fuera de lo aceptado, el hijo incluido también sale,
     * salvo que sea obligatorio: ahí se arrastra al padre.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, QuoteItem>  $created
     */
    private function linkIncludedItems(array $rows, array $created): void
    {
        $byId = [];

        foreach ($created as $item) {
            $byId[$item->getKey()] = $item;
        }

        foreach ($rows as $index => $row) {
            $target = $row['included_in'] ?? null;
            $item = $created[$index] ?? null;

            if ($item === null || $item->unit_price !== null || $target === null || $target === '') {
                continue;
            }

            $parentIndex = filter_var($target, FILTER_VALIDATE_INT);
            $parent = $parentIndex === false ? null : ($created[$parentIndex] ?? null);

            if ($parent === null || $parentIndex === $index || $parent->unit_price === null) {
                continue;
            }

            $item->included_in_item_id = $parent->getKey();
            $item->save();
        }

        foreach ($created as $item) {
            if ($item->included_in_item_id === null) {
                continue;
            }

            $parent = $byId[$item->included_in_item_id] ?? null;

            if ($parent === null) {
                $item->included_in_item_id = null;
                $item->save();
                continue;
            }

            if (! $item->is_selected) {
                continue;
            }

            if (! $parent->is_selected) {
                if ($item->is_required) {
                    $parent->is_selected = true;
                    $parent->save();
                } else {
                    $item->is_selected = false;
                    $item->save();
                }
            }
        }
    }

    /**
     * Calcula monto, total aceptado y retención **en memoria**.
     * El llamador decide cuándo guardar.
     */
    public function applyTotals(Quote $quote, Collection $items): void
    {
        $hasPricing = $this->itemsHavePricing($items);

        if ($hasPricing) {
            $quote->amount = $this->itemsTotal($items);
        }

        $alreadyAccepted = $quote->accepted_at !== null
            || in_array($quote->status, ['Aceptado', 'Pagado'], true);

        $quote->accepted_subtotal = ($alreadyAccepted && $hasPricing)
            ? $this->itemsTotal($items, true)
            : null;

        $quote->isr_retention = $this->isrRetentionFor(
            $quote->contractBase(),
            (float) ($quote->percentage_discount ?? 0),
            (bool) $quote->needs_invoice,
            $quote->client_id
        );
    }

    /**
     * Recalcula con lo que hay en base de datos y guarda.
     */
    public function recalculate(Quote $quote): void
    {
        $this->applyTotals($quote, $quote->items()->orderBy('sort_order')->get());
        $quote->save();
    }

    /**
     * Marca la cotización como aceptada con la selección actual de conceptos.
     * Es el mismo camino que usa el panel del admin y el link público.
     */
    public function accept(Quote $quote): void
    {
        $quote->status = 'Aceptado';
        $quote->accepted_at = $quote->accepted_at ?? now();

        $this->applyTotals($quote, $quote->items()->orderBy('sort_order')->get());
        $quote->save();
    }

    /**
     * Al salir de "Aceptado" se deja de cobrar el total aceptado y se vuelve
     * al monto cotizado. `accepted_at` se conserva como historial.
     */
    public function clearAcceptanceTotal(Quote $quote): void
    {
        $quote->accepted_subtotal = null;
        $quote->isr_retention = $this->isrRetentionFor(
            (float) ($quote->amount ?? 0),
            (float) ($quote->percentage_discount ?? 0),
            (bool) $quote->needs_invoice,
            $quote->client_id
        );
    }

    /**
     * Retención de ISR (RESICO): solo persona moral con factura.
     */
    public function isrRetentionFor(float $base, float $discount, bool $needsInvoice, ?int $clientId): float
    {
        if (! $needsInvoice || ! $clientId) {
            return 0.0;
        }

        $client = Client::find($clientId);

        if (! $client || $client->regimen_fiscal !== 'persona_moral') {
            return 0.0;
        }

        $subtotal = $base;

        if ($discount > 0) {
            $subtotal -= $subtotal * ($discount / 100);
        }

        return round(max(0, $subtotal) * self::ISR_RATE, 2);
    }

    /**
     * Total final: base con descuento, más IVA si se factura, menos retención.
     */
    public function finalAmount(float $base, float $discount, bool $needsInvoice, float $isrRetention, bool $appliesRetention): float
    {
        $amount = $base;

        if ($discount > 0) {
            $amount -= $amount * ($discount / 100);
        }

        if ($needsInvoice) {
            $amount *= 1 + self::IVA_RATE;
        }

        if ($appliesRetention && $isrRetention > 0) {
            $amount -= $isrRetention;
        }

        return round(max(0, $amount), 2);
    }

    /**
     * Copia de los conceptos para guardar junto a una aceptación.
     */
    public function snapshot(Collection $items): array
    {
        return $items->map(fn (QuoteItem $item) => [
            'id' => $item->getKey(),
            'name' => $item->name,
            'quantity' => (float) $item->quantity,
            'unit_price' => $item->unit_price,
            'included_in_item_id' => $item->included_in_item_id,
            'included_in_name' => $item->included_in_name,
            'subtotal' => $item->subtotal,
            'is_selected' => (bool) $item->is_selected,
        ])->values()->all();
    }

    private function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private function cleanText(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }
}
