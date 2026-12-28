<?php

namespace App\Http\Controllers;

use App\Models\SiteSetting;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Configuraciones generales del sistema (back-office).
 *
 * Aquí viven los interruptores que cambian el comportamiento de la app sin
 * tocar código: por ahora, si las cotizaciones públicas muestran el espacio
 * de firma digital al aceptar.
 */
class GeneralSettingsController extends Controller
{
    public function index()
    {
        return Inertia::render('Admin/Settings/Index', [
            'quoteSignatureEnabled' => SiteSetting::quoteSignatureEnabled(),
        ]);
    }

    public function updateQuoteSignature(Request $request)
    {
        $validated = $request->validate([
            'enabled' => 'required|boolean',
        ]);

        SiteSetting::put(
            SiteSetting::QUOTE_SIGNATURE_KEY,
            $validated['enabled'] ? '1' : '0'
        );

        return redirect()->back()->with('flash', [
            'message' => $validated['enabled']
                ? 'La firma digital quedó activada en las cotizaciones.'
                : 'La firma digital quedó desactivada en las cotizaciones.',
            'type' => 'success',
        ]);
    }
}
