<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Cifra las credenciales de soporte de los hostings que quedaron en texto plano.
 *
 * El modelo `HostingClient` ya cifra al escribir (`encrypted` / `encrypted:array`),
 * pero lo que estaba en la base antes del cambio sigue legible para cualquiera
 * que abra MySQL o un respaldo. Este comando hace la pasada de una sola vez, es
 * idempotente y no mueve `updated_at`; la migración de F2-2 lo llama sola.
 *
 * Se puede volver a correr a mano después de restaurar un respaldo viejo:
 * `php artisan hosting:encrypt-credentials --dry-run` para revisar primero.
 *
 * También sirve de diagnóstico cuando la ficha de un hosting responde
 * "The payload is invalid.": `--dry-run` dice cuántos valores siguen en claro,
 * cuántos quedaron como cadena vacía (que el modelo no puede descifrar) y
 * cuántos traen un sobre cifrado que la `APP_KEY` actual no abre.
 */
class EncryptHostingCredentials extends Command
{
    /**
     * Columnas que guardan credenciales.
     *
     * @var array<int, string>
     */
    private const COLUMNS = ['support_password', 'support_credentials'];

    protected $signature = 'hosting:encrypt-credentials
        {--dry-run : Sólo cuenta lo que se cifraría, sin escribir en la base}';

    protected $description = 'Cifra las credenciales de hosting que siguen en texto plano.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $pending = 0;
        $already = 0;
        $empty = 0;
        $cleared = 0;

        /**
         * Valores que ya traen forma de sobre de Laravel pero no se descifran
         * con la `APP_KEY` actual (típico de una llave rotada o de un respaldo
         * restaurado). No se tocan: volver a cifrarlos los dejaría doblemente
         * cifrados y la contraseña original se perdería de vista.
         *
         * @var array<int, string> $unreadable
         */
        $unreadable = [];

        // Por bloques: la tabla es chica, pero un servidor compartido agradece
        // no cargar todo en memoria ni bloquear la tabla de un solo golpe.
        DB::table('hosting_clients')
            ->select(['id', ...self::COLUMNS])
            ->chunkById(200, function ($rows) use ($dryRun, &$pending, &$already, &$empty, &$cleared, &$unreadable): void {
                foreach ($rows as $row) {
                    $updates = [];

                    foreach (self::COLUMNS as $column) {
                        $value = $row->{$column};

                        if ($value === null) {
                            $empty++;

                            continue;
                        }

                        // La cadena vacía no se puede descifrar y hace que el
                        // modelo lance "The payload is invalid.": se limpia.
                        if ($value === '') {
                            $cleared++;
                            $updates[$column] = null;

                            continue;
                        }

                        if ($this->isEncrypted($value)) {
                            $already++;

                            continue;
                        }

                        if ($this->looksEncrypted($value)) {
                            $unreadable[] = sprintf('hosting_clients#%d.%s', $row->id, $column);

                            continue;
                        }

                        $pending++;
                        $updates[$column] = Crypt::encryptString($value);
                    }

                    // Sin `timestamps`: cifrar no es un cambio de negocio.
                    if ($updates !== [] && ! $dryRun) {
                        DB::table('hosting_clients')->where('id', $row->id)->update($updates);
                    }
                }
            });

        $message = sprintf(
            '%s %d credencial(es); %d ya estaban cifradas; %d campos vacíos.',
            $dryRun ? 'Se cifrarían' : 'Se cifraron',
            $pending,
            $already,
            $empty,
        );

        if ($dryRun) {
            $this->info($message.' No se escribió nada (--dry-run).');
        } else {
            $this->info($message);
        }

        if ($cleared > 0) {
            $this->line(sprintf(
                '%s %d campo(s) que tenían cadena vacía (rompían la ficha del hosting).',
                $dryRun ? 'Se limpiarían' : 'Se limpiaron',
                $cleared,
            ));
        }

        if ($unreadable !== []) {
            // No se cuentan como error de ejecución: el comando sigue siendo
            // seguro de correr; el aviso es para que una persona lo revise.
            $this->warn(sprintf(
                '%d valor(es) parecen cifrados pero no se descifran con la APP_KEY actual; no se tocaron:',
                count($unreadable),
            ));
            $this->warn('  '.implode(', ', $unreadable));
            $this->warn('  Suele ser una APP_KEY distinta a la que cifró el dato (llave rotada o respaldo restaurado).');
            Log::warning('Credenciales de hosting que no se descifran con la APP_KEY actual.', [
                'columns' => $unreadable,
            ]);
        }

        if (! $dryRun && $pending > 0) {
            Log::info('Credenciales de hosting cifradas.', ['encrypted' => $pending]);
        }

        return self::SUCCESS;
    }

    /**
     * Un valor ya cifrado se descifra sin error; uno en claro (texto o JSON)
     * lanza `DecryptException` y hay que volver a cifrarlo.
     */
    private function isEncrypted(string $value): bool
    {
        try {
            Crypt::decryptString($value);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }

    /**
     * ¿Trae la forma de un sobre de Laravel (`base64` de un JSON con `iv`,
     * `value` y `mac`)? Sirve para distinguir "texto plano que hay que cifrar"
     * de "cifrado con otra llave", que no se debe volver a cifrar.
     */
    private function looksEncrypted(string $value): bool
    {
        $decoded = base64_decode($value, true);

        if ($decoded === false) {
            return false;
        }

        $payload = json_decode($decoded, true);

        return is_array($payload)
            && isset($payload['iv'], $payload['value'], $payload['mac']);
    }
}
