<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;
use ZipArchive;

/**
 * Respaldos de la base de datos y de los archivos públicos.
 *
 * Se escriben comprimidos (`.sql.gz`) directamente en el disco configurado en
 * `config/backup.php`, sin cargar la base completa en memoria: el volcado se
 * escribe por streaming en un archivo temporal y luego se copia al disco.
 */
class BackupService
{
    /** Filas por sentencia INSERT (mantiene el archivo legible y pequeño). */
    private const ROWS_PER_INSERT = 100;

    protected string $disk;

    protected string $directory;

    public function __construct(
        protected ?string $connection = null,
        ?string $disk = null,
        ?string $directory = null,
    ) {
        $this->disk = $disk ?: (string) config('backup.disk', 'local');
        $this->directory = trim((string) ($directory ?: config('backup.path', 'backups')), '/');
    }

    public function disk(): string
    {
        return $this->disk;
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /**
     * Genera el respaldo de la base de datos.
     *
     * @return array{path: string, bytes: int, tables: int, rows: int}
     */
    public function createDatabaseBackup(): array
    {
        $connection = DB::connection($this->connection);
        $tables = $this->tablesFor($connection);

        if ($tables === []) {
            throw new RuntimeException('La base de datos no tiene tablas que respaldar.');
        }

        $temporary = $this->temporaryFile('dtw-db-');
        $rows = 0;

        try {
            // Con mysqldump instalado el volcado es más rápido y respeta
            // rutinas/triggers. Si no está disponible, se hace por PDO.
            $usedMysqldump = $this->dumpWithMysqldump($connection, $temporary.'.sql');

            if ($usedMysqldump) {
                $this->compress($temporary.'.sql', $temporary);
            } else {
                $rows = $this->writePdoDump($connection, $tables, $temporary);
            }

            if (! $this->containsCreateTable($temporary)) {
                throw new RuntimeException('El respaldo generado no contiene definiciones de tablas; se descarta.');
            }

            $filename = sprintf(
                'db-%s-%s.sql.gz',
                $this->safeName($connection->getName()),
                now()->format('Y-m-d_His'),
            );

            return $this->store($temporary, $filename) + ['tables' => count($tables), 'rows' => $rows];
        } finally {
            $this->deleteTemporaryFiles($temporary);
        }
    }

    /**
     * Comprime storage/app/public (documentos de clientes, comprobantes e
     * imágenes de la landing) para poder restaurar el sistema completo.
     *
     * @return array{path: string, bytes: int, files: int}
     */
    public function createStorageArchive(): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('La extensión `zip` de PHP no está habilitada, no se pueden respaldar los archivos.');
        }

        $source = storage_path('app/public');

        if (! is_dir($source)) {
            throw new RuntimeException('No existe la carpeta storage/app/public.');
        }

        $temporary = $this->temporaryFile('dtw-files-');
        $zip = new ZipArchive;

        if ($zip->open($temporary, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('No se pudo crear el archivo ZIP de respaldo.');
        }

        $files = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        try {
            foreach ($iterator as $file) {
                if (! $file->isFile()) {
                    continue;
                }

                $path = $file->getPathname();
                $zip->addFile($path, str_replace('\\', '/', substr($path, strlen($source) + 1)));
                $files++;
            }
        } finally {
            $zip->close();
        }

        if ($files === 0) {
            $this->deleteTemporaryFiles($temporary);

            throw new RuntimeException('storage/app/public está vacío; no se generó respaldo de archivos.');
        }

        try {
            return $this->store($temporary, sprintf('files-%s.zip', now()->format('Y-m-d_His'))) + ['files' => $files];
        } finally {
            $this->deleteTemporaryFiles($temporary);
        }
    }

    /**
     * Borra los respaldos más viejos que `$keepDays`, conservando la copia más
     * reciente de cada uno de los últimos `$keepMonthly` meses.
     *
     * @return array<int, string> rutas eliminadas
     */
    public function prune(?int $keepDays = null, ?int $keepMonthly = null): array
    {
        $keepDays ??= (int) config('backup.keep_days', 30);
        $keepMonthly ??= (int) config('backup.keep_monthly', 6);

        $disk = Storage::disk($this->disk);

        $files = collect($disk->files($this->directory))
            ->filter(fn (string $path): bool => preg_match('/^(db|files)-.+\.(sql\.gz|zip)$/', basename($path)) === 1)
            ->sortDesc()
            ->values();

        $cutoff = now()->subDays($keepDays);
        $keptMonths = [];
        $deleted = [];

        foreach ($files as $path) {
            $createdAt = $this->timestampFrom($path);

            if ($createdAt !== null && $createdAt->greaterThanOrEqualTo($cutoff)) {
                continue;
            }

            $month = $createdAt?->format('Y-m') ?? 'sin-fecha';

            if (! isset($keptMonths[$month]) && count($keptMonths) < $keepMonthly) {
                $keptMonths[$month] = $path;

                continue;
            }

            $deleted[] = $path;
        }

        if ($deleted !== []) {
            $disk->delete($deleted);
        }

        return $deleted;
    }

    /**
     * Copia un archivo temporal al disco de respaldos.
     *
     * @return array{path: string, bytes: int}
     */
    private function store(string $temporary, string $filename): array
    {
        $path = $this->directory.'/'.$filename;
        $stream = fopen($temporary, 'rb');

        if ($stream === false) {
            throw new RuntimeException('No se pudo leer el respaldo temporal.');
        }

        try {
            Storage::disk($this->disk)->put($path, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return [
            'path' => $path,
            'bytes' => (int) Storage::disk($this->disk)->size($path),
        ];
    }

    /**
     * Volcado completo por PDO (MySQL/MariaDB y SQLite).
     *
     * @param  array<int, string>  $tables
     */
    private function writePdoDump(ConnectionInterface $connection, array $tables, string $target): int
    {
        $handle = gzopen($target, 'wb9');

        if ($handle === false) {
            throw new RuntimeException('No se pudo comprimir el respaldo.');
        }

        $driver = $connection->getDriverName();
        $rows = 0;

        try {
            gzwrite($handle, $this->header($connection));
            gzwrite($handle, sprintf(
                "-- Respaldo DTW · conexión %s · %s\n",
                $connection->getName(),
                now()->toDateTimeString(),
            ));

            foreach ($tables as $table) {
                $rows += $this->writeTable($handle, $connection, $table, $driver);
            }

            gzwrite($handle, "\n-- Fin del respaldo --\n");
        } finally {
            gzclose($handle);
        }

        return $rows;
    }

    private function header(ConnectionInterface $connection): string
    {
        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n";
        }

        return "PRAGMA foreign_keys=OFF;\n\n";
    }

    /**
     * @param  resource  $handle
     */
    private function writeTable($handle, ConnectionInterface $connection, string $table, string $driver): int
    {
        $pdo = $connection->getPdo();
        $quoted = $this->quoteIdentifier($table, $driver);

        gzwrite($handle, "\n-- Tabla: {$table}\n");
        gzwrite($handle, "DROP TABLE IF EXISTS {$quoted};\n");
        gzwrite($handle, $this->tableDefinition($pdo, $table, $driver).";\n");

        $statement = $pdo->query("SELECT * FROM {$quoted}", PDO::FETCH_ASSOC);

        if ($statement === false) {
            throw new RuntimeException("No se pudo leer la tabla {$table}.");
        }

        $columns = null;
        $buffer = [];
        $rows = 0;

        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $columns ??= array_keys($row);
            $buffer[] = '('.implode(', ', array_map(fn ($value) => $this->literal($pdo, $value), array_values($row))).')';
            $rows++;

            if (count($buffer) >= self::ROWS_PER_INSERT) {
                $this->flushInsert($handle, $quoted, $columns, $buffer, $driver);
                $buffer = [];
            }
        }

        if ($buffer !== [] && $columns !== null) {
            $this->flushInsert($handle, $quoted, $columns, $buffer, $driver);
        }

        $statement->closeCursor();

        return $rows;
    }

    /**
     * @param  resource  $handle
     * @param  array<int, string>  $columns
     * @param  array<int, string>  $values
     */
    private function flushInsert($handle, string $quotedTable, array $columns, array $values, string $driver): void
    {
        $columnList = implode(', ', array_map(
            fn (string $column) => $this->quoteIdentifier($column, $driver),
            $columns,
        ));

        gzwrite($handle, sprintf(
            "INSERT INTO %s (%s) VALUES\n%s;\n",
            $quotedTable,
            $columnList,
            implode(",\n", $values),
        ));
    }

    private function tableDefinition(PDO $pdo, string $table, string $driver): string
    {
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $statement = $pdo->query('SHOW CREATE TABLE '.$this->quoteIdentifier($table, $driver));

            if ($statement === false) {
                throw new RuntimeException("No se pudo obtener la estructura de {$table}.");
            }

            $row = $statement->fetch(PDO::FETCH_NUM);
            $statement->closeCursor();

            return (string) ($row[1] ?? '');
        }

        $statement = $pdo->prepare("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?");
        $statement->execute([$table]);
        $sql = $statement->fetchColumn();
        $statement->closeCursor();

        return (string) ($sql ?: '');
    }

    /**
     * @return array<int, string>
     */
    private function tablesFor(ConnectionInterface $connection): array
    {
        $driver = $connection->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $statement = $connection->getPdo()->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");

            if ($statement === false) {
                throw new RuntimeException('No se pudo listar las tablas de la base de datos.');
            }

            $tables = $statement->fetchAll(PDO::FETCH_COLUMN);
            $statement->closeCursor();

            return array_values(array_map('strval', $tables));
        }

        $rows = $connection->select(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name",
        );

        return array_map(
            fn ($row) => is_object($row) ? (string) $row->name : (string) ((array) $row)['name'],
            $rows,
        );
    }

    private function literal(PDO $pdo, mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        $quoted = $pdo->quote((string) $value);

        // PDO::quote devuelve false si el driver no puede escapar el valor.
        return $quoted === false ? 'NULL' : $quoted;
    }

    private function quoteIdentifier(string $identifier, string $driver): string
    {
        return in_array($driver, ['mysql', 'mariadb'], true)
            ? '`'.str_replace('`', '``', $identifier).'`'
            : '"'.str_replace('"', '""', $identifier).'"';
    }

    /**
     * Usa mysqldump si está configurado y disponible. Devuelve true cuando el
     * archivo SQL quedó escrito en `$target`.
     */
    private function dumpWithMysqldump(ConnectionInterface $connection, string $target): bool
    {
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return false;
        }

        $binary = $this->mysqldumpBinary();

        if ($binary === null) {
            return false;
        }

        $config = $connection->getConfig();
        $command = array_values(array_filter([
            $binary,
            '--single-transaction',
            '--quick',
            '--routines',
            '--default-character-set=utf8mb4',
            '--host='.($config['host'] ?? '127.0.0.1'),
            '--port='.($config['port'] ?? '3306'),
            '--user='.($config['username'] ?? 'root'),
            '--result-file='.$target,
            $config['database'] ?? null,
        ], fn ($part) => $part !== null && $part !== ''));

        // proc_open con arreglo evita el shell y escribe el volcado directamente
        // en `--result-file`, así que no se carga la base en memoria.
        $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (! is_resource($process)) {
            return false;
        }

        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        if ($exitCode !== 0 || ! is_file($target) || filesize($target) === 0) {
            report(new RuntimeException('mysqldump falló: '.trim($stderr)));

            return false;
        }

        return true;
    }

    private function mysqldumpBinary(): ?string
    {
        $configured = (string) config('backup.mysqldump', '');

        if ($configured !== '' && is_file($configured)) {
            return $configured;
        }

        return (new ExecutableFinder)->find('mysqldump');
    }

    private function compress(string $source, string $target): void
    {
        $input = fopen($source, 'rb');
        $output = gzopen($target, 'wb9');

        if ($input === false || $output === false) {
            throw new RuntimeException('No se pudo comprimir el respaldo de mysqldump.');
        }

        try {
            while (! feof($input)) {
                $chunk = fread($input, 1 << 20);

                if ($chunk === false) {
                    break;
                }

                gzwrite($output, $chunk);
            }
        } finally {
            fclose($input);
            gzclose($output);
        }
    }

    /**
     * Comprueba que el .gz recién generado sea legible y contenga tablas.
     */
    private function containsCreateTable(string $path): bool
    {
        $handle = @gzopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        try {
            while (! gzeof($handle)) {
                $chunk = gzread($handle, 1 << 16);

                if ($chunk === false) {
                    return false;
                }

                if (str_contains($chunk, 'CREATE TABLE')) {
                    return true;
                }
            }
        } finally {
            gzclose($handle);
        }

        return false;
    }

    private function temporaryFile(string $prefix): string
    {
        $path = tempnam(sys_get_temp_dir(), $prefix);

        if ($path === false) {
            throw new RuntimeException('No se pudo crear un archivo temporal para el respaldo.');
        }

        return $path;
    }

    private function deleteTemporaryFiles(string $temporary): void
    {
        foreach ([$temporary, $temporary.'.sql'] as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    private function safeName(?string $name): string
    {
        return preg_replace('/[^A-Za-z0-9_-]+/', '-', $name ?: 'default') ?: 'default';
    }

    private function timestampFrom(string $path): ?CarbonImmutable
    {
        if (preg_match('/(\d{4}-\d{2}-\d{2})_(\d{6})/', basename($path), $matches) !== 1) {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat(
                'Y-m-d_His',
                $matches[1].'_'.$matches[2],
                (string) config('app.timezone'),
            ) ?: null;
        } catch (Throwable) {
            return null;
        }
    }
}
