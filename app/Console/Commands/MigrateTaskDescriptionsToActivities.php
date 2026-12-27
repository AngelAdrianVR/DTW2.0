<?php

namespace App\Console\Commands;

use App\Models\Task;
use App\Models\TaskActivity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Convierte la descripción histórica de cada tarea en actividades del checklist.
 *
 * Antes el detalle del trabajo se escribía como descripción libre (HTML del
 * editor o texto con saltos de línea). Ahora la tarea se organiza con
 * actividades, así que este comando hace una pasada de una sola vez: cada
 * línea o párrafo de la descripción se vuelve una actividad. Es idempotente
 * (no repite títulos que la tarea ya tenga), respeta el estado (una tarea
 * "Completada" deja sus actividades marcadas) y no borra la descripción
 * original: sirve como respaldo y el asistente la sigue leyendo.
 *
 * Se puede volver a correr a mano después de restaurar un respaldo viejo:
 * `php artisan tasks:descriptions-to-activities --dry-run` para revisar primero.
 */
class MigrateTaskDescriptionsToActivities extends Command
{
    /**
     * Límite de `task_activities.title` (VARCHAR 255).
     */
    private const MAX_TITLE = 255;

    protected $signature = 'tasks:descriptions-to-activities
        {--dry-run : Sólo cuenta lo que se crearía, sin escribir en la base}';

    protected $description = 'Convierte las descripciones de tareas anteriores en actividades del checklist.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $tasks = 0;
        $created = 0;
        $skipped = 0;
        $empty = 0;

        // Por bloques: son cientos de tareas y cada pasada inserta varias filas.
        Task::query()
            ->whereNotNull('description')
            ->where('description', '!=', '')
            ->with('activities')
            ->chunkById(100, function ($chunk) use ($dryRun, &$tasks, &$created, &$skipped, &$empty): void {
                foreach ($chunk as $task) {
                    $tasks++;

                    $lines = $this->parseLines($task->description);

                    if ($lines === []) {
                        $empty++;

                        continue;
                    }

                    // Títulos ya presentes (comparación sin mayúsculas ni espacios extra).
                    $existing = $task->activities
                        ->mapWithKeys(fn (TaskActivity $activity) => [mb_strtolower($activity->title) => true])
                        ->all();

                    $next = $task->activities->isEmpty()
                        ? 0
                        : ((int) $task->activities->max('sort_order')) + 1;

                    $done = $task->status === 'Completada';
                    $now = now();
                    $rows = [];

                    foreach ($lines as $line) {
                        $key = mb_strtolower($line);

                        if (isset($existing[$key])) {
                            $skipped++;

                            continue;
                        }

                        $existing[$key] = true;
                        $rows[] = [
                            'task_id' => $task->id,
                            'title' => $line,
                            'is_done' => $done,
                            'sort_order' => $next++,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }

                    if ($rows === []) {
                        continue;
                    }

                    $created += count($rows);

                    if (! $dryRun) {
                        TaskActivity::insert($rows);
                    }
                }
            });

        $message = sprintf(
            '%s %d actividad(es) en %d tarea(s) con descripción; %d línea(s) ya existían como actividad; %d descripción(es) sin texto útil.',
            $dryRun ? 'Se crearían' : 'Se crearon',
            $created,
            $tasks - $empty,
            $skipped,
            $empty,
        );

        if ($dryRun) {
            $this->info($message.' No se escribió nada (--dry-run).');

            return self::SUCCESS;
        }

        $this->info($message);

        if ($created > 0) {
            Log::info('Descripciones de tareas convertidas en actividades.', [
                'tasks' => $tasks - $empty,
                'activities' => $created,
            ]);
        }

        return self::SUCCESS;
    }

    /**
     * Extrae las líneas de una descripción histórica.
     *
     * Puede venir como JSON de Quill, como HTML pegado del editor
     * (contentEditable: `<div>`, `<br>`) o como texto plano con saltos de
     * línea. Las viñetas iniciales se quitan porque la checklist ya dibuja su
     * propio control, y las líneas más largas que `task_activities.title` se
     * parten por palabras.
     *
     * @return array<int, string>
     */
    public function parseLines(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        $text = $raw;

        // Descripciones de Quill guardadas como JSON (`{"ops":[...]}`).
        $decoded = json_decode($text, true);
        if (is_array($decoded) && isset($decoded['ops'])) {
            $text = collect($decoded['ops'])
                ->map(fn ($op) => is_string($op['insert'] ?? null) ? $op['insert'] : '')
                ->implode('');
        }

        // HTML pegado del editor enriquecido: los bloques marcan los saltos.
        if (preg_match('/<\/?(div|p|br|ul|ol|li|span|strong|em|b|i|u|a|h[1-6]|blockquote|pre|code|table|tr|td)\b/i', $text)) {
            $text = preg_replace('/<br\s*\/?>/i', "\n", $text);
            // Apertura y cierre de bloque: el editor corta línea en los dos lados,
            // y a veces el HTML llega sin cierre antes del siguiente `<div>`.
            $text = preg_replace('/<\/?(div|p|li|h[1-6]|blockquote|pre|tr|ul|ol)\b[^>]*>/i', "\n", $text);
            $text = preg_replace('/<[^>]+>/', '', $text);
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        // Espacios raros que deja el copiar/pegar desde el navegador.
        $text = str_replace(["\u{00A0}", "\u{FEFF}", "\u{200B}", "\r"], [' ', '', '', ''], $text);

        $lines = [];

        foreach (preg_split('/\n+/u', $text) ?: [] as $line) {
            $line = trim(preg_replace('/\s+/u', ' ', $line));

            // Viñetas o numeración inicial: la checklist ya pone su control.
            $line = trim(preg_replace('/^([-•*·+♦▪▸○●■□►▶–—]|\d+[.)])\s*/u', '', $line));

            if ($line === '') {
                continue;
            }

            foreach ($this->chunkLine($line) as $piece) {
                $lines[] = $piece;
            }
        }

        return $lines;
    }

    /**
     * Parte una línea por palabras para que quepa en `task_activities.title`.
     *
     * @return array<int, string>
     */
    private function chunkLine(string $line): array
    {
        if (mb_strlen($line) <= self::MAX_TITLE) {
            return [$line];
        }

        $pieces = [];
        $current = '';

        foreach (preg_split('/\s+/u', $line) ?: [] as $word) {
            // Palabra absurdamente larga (una URL, por ejemplo): se corta a la fuerza.
            while (mb_strlen($word) > self::MAX_TITLE) {
                if ($current !== '') {
                    $pieces[] = $current;
                    $current = '';
                }

                $pieces[] = mb_substr($word, 0, self::MAX_TITLE);
                $word = mb_substr($word, self::MAX_TITLE);
            }

            $candidate = $current === '' ? $word : $current.' '.$word;

            if (mb_strlen($candidate) <= self::MAX_TITLE) {
                $current = $candidate;

                continue;
            }

            $pieces[] = $current;
            $current = $word;
        }

        if ($current !== '') {
            $pieces[] = $current;
        }

        return $pieces;
    }
}
