<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * Reemplazo tolerante del cast `encrypted:array`.
 *
 * Al escribir hace exactamente lo mismo que Laravel: guarda el JSON cifrado con
 * la `APP_KEY`. Al leer, en cambio, no revienta si el renglón quedó de antes:
 *
 *  - `NULL` o cadena vacía → `null` (no hay credenciales).
 *  - Texto plano de antes de F2-2, o cifrado con otra `APP_KEY` → se devuelve
 *    lo que haya en JSON, para que la ficha del hosting siga abriendo.
 *
 * `encrypted:array` lanza `DecryptException` ("The payload is invalid.") en
 * esos casos y, como `show()` manda el modelo completo a Inertia, un solo
 * renglón viejo tumbaba la pantalla con un 500. La reparación de esos renglones
 * es `php artisan hosting:encrypt-credentials`.
 */
class EncryptedArray implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return array<int|string, mixed>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        $decoded = json_decode($this->plano((string) $value, $model, $key), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Crypt::encryptString(is_string($value) ? $value : (string) json_encode($value));
    }

    /**
     * Texto en claro del valor guardado. Si no se puede descifrar se devuelve
     * tal cual y se deja rastro en el log: eso sólo pasa con datos viejos y
     * conviene saber que siguen ahí.
     */
    private function plano(string $value, Model $model, string $key): string
    {
        try {
            return Crypt::decryptString($value);
        } catch (DecryptException $e) {
            Log::warning('Valor cifrado ilegible en la base; se leyó tal cual.', [
                'model' => $model::class,
                'id' => $model->getKey(),
                'column' => $key,
                'error' => $e->getMessage(),
            ]);

            return $value;
        }
    }
}
