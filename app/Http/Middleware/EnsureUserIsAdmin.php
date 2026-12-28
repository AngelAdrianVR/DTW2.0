<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restringe una ruta a los usuarios con rol `admin` (usuarios, sitio público,
 * borrados y montos). Un operador autenticado recibe 403, no un redirect.
 */
class EnsureUserIsAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->isAdmin(), 403, 'Esta sección es solo para administradores.');

        return $next($request);
    }
}
