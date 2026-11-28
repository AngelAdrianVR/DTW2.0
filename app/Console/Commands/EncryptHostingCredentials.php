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

        // Por bloques: la tabla es chica, pero un servidor compartido agradece
        // no cargar todo en memoria ni bloquear la tabla de un solo golpe.
        DB::table('hosting_clients')
            ->select(['id', ...self::COLUMNS])
            ->chunkById(200, function ($rows) use ($dryRun, &$pending, &$already, &$empty): void {
                foreach ($rows as $row) {
                    $updates = [];

                    foreach (self::COLUMNS as $column) {
                        $value = $row->{$column};

                        if ($value === null || $value === '') {
                            $empty++;

                            continue;
                        }

                        if ($this->isEncrypted($value)) {
                            $already++;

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

            return self::SUCCESS;
        }

        $this->info($message);

        if ($pending > 0) {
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
}
