<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Catálogo de cuentas bancarias para las cotizaciones.
 *
 * Se administra desde el mismo modal del formulario de cotización, por eso
 * responde JSON y no navega con Inertia: así se puede crear, editar o borrar
 * sin perder lo que se lleva capturado en la cotización.
 */
class BankAccountController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json($this->accounts());
    }

    public function store(Request $request): JsonResponse
    {
        $account = BankAccount::create($this->validated($request));

        return response()->json($account, 201);
    }

    public function update(Request $request, BankAccount $bankAccount): JsonResponse
    {
        $bankAccount->update($this->validated($request));

        return response()->json($bankAccount->fresh());
    }

    public function destroy(BankAccount $bankAccount): JsonResponse
    {
        $bankAccount->delete();

        return response()->json(['message' => 'Cuenta bancaria eliminada.']);
    }

    /**
     * Lista ordenada por banco para que el modal siempre se lea igual.
     */
    private function accounts(): \Illuminate\Database\Eloquent\Collection
    {
        return BankAccount::query()
            ->orderBy('bank_name')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array<string, string|null>
     */
    private function validated(Request $request): array
    {
        $validated = $request->validate([
            'bank_name' => ['required', 'string', 'max:255'],
            'account_holder' => ['required', 'string', 'max:255'],
            'account_number' => ['nullable', 'string', 'max:50'],
            'clabe' => ['nullable', 'string', 'max:30'],
        ]);

        $validated['bank_name'] = trim($validated['bank_name']);
        $validated['account_holder'] = trim($validated['account_holder']);
        $validated['account_number'] = $this->clean($validated['account_number'] ?? null);
        $validated['clabe'] = $this->clean($validated['clabe'] ?? null);

        // La CLABE siempre es de 18 dígitos; se limpian espacios antes de
        // revisarla para que pegarla desde el banco no marque error.
        if ($validated['clabe'] !== null && ! preg_match('/^\d{18}$/', $validated['clabe'])) {
            throw ValidationException::withMessages([
                'clabe' => 'La CLABE debe tener exactamente 18 dígitos.',
            ]);
        }

        // Una cuenta sin número ni CLABE no sirve para pagar. Se pide una de
        // las dos, no ambas, porque hay bancos que sólo comparten una.
        if ($validated['account_number'] === null && $validated['clabe'] === null) {
            throw ValidationException::withMessages([
                'account_number' => 'Captura el número de cuenta o la CLABE.',
            ]);
        }

        return $validated;
    }

    private function clean(?string $value): ?string
    {
        $value = preg_replace('/\s+/', '', trim((string) $value));

        return $value === '' ? null : $value;
    }
}
