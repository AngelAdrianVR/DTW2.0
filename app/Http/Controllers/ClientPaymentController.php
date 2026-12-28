<?php

namespace App\Http\Controllers;

use App\Models\ClientPayment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Storage;

class ClientPaymentController extends Controller
{
    public function index()
    {
        //
    }

    public function create()
    {
        //
    }

    public function store(Request $request)
    {
        $this->authorize('create', ClientPayment::class);

        // 1. Validamos los datos, incluyendo el archivo 'receipt'
        $validated = $request->validate([
            'client_id' => 'required|exists:clients,id',
            'quote_id' => 'nullable|exists:quotes,id',
            'amount' => 'required|numeric|min:0.01',
            'payment_date' => 'required|date',
            'notes' => 'nullable|string',
            'receipt' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120', // Máximo 5MB
        ]);

        // 2. Si el request trae un archivo, lo guardamos en la carpeta public/receipts
        if ($request->hasFile('receipt')) {
            $validated['receipt'] = $request->file('receipt')->store('receipts', 'public');
        }

        // 3. Creamos el registro del pago con la ruta del archivo ya incluida.
        // ClientPaymentObserver recalcula el estado de la cotización comparando
        // contra el saldo real (final_amount), así que aquí no hace falta nada más.
        ClientPayment::create($validated);

        return Redirect::back()->with('success', 'Pago registrado con éxito.');
    }

    public function show(ClientPayment $clientPayment)
    {
        //
    }

    public function edit(ClientPayment $clientPayment)
    {
        //
    }

    public function update(Request $request, ClientPayment $clientPayment)
    {
        $this->authorize('update', $clientPayment);

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'payment_date' => 'required|date',
            'notes' => 'nullable|string',
            'receipt' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
        ]);

        if ($request->hasFile('receipt')) {
            // Eliminar archivo anterior si existe
            if ($clientPayment->receipt) {
                Storage::disk('public')->delete($clientPayment->receipt);
            }
            $validated['receipt'] = $request->file('receipt')->store('receipts', 'public');
        }

        // ClientPaymentObserver recalcula el estado de la cotización afectada.
        $clientPayment->update($validated);

        return Redirect::back()->with('success', 'Pago actualizado con éxito.');
    }

    public function destroy(ClientPayment $clientPayment)
    {
        $this->authorize('delete', $clientPayment);

        if ($clientPayment->receipt) {
            Storage::disk('public')->delete($clientPayment->receipt);
        }

        // ClientPaymentObserver recalcula el estado de la cotización tras el delete.
        $clientPayment->delete();

        return Redirect::back()->with('success', 'Pago eliminado con éxito.');
    }
}
