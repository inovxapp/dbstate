<?php

namespace InovXapp\DBState\Internal;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use InovXapp\DBState\Internal\ConsoleUx;
use InovXapp\DBState\Support\Internal\ConfigHelper;
use InovXapp\DBState\Support\Internal\DbStatePathHelper;

/**
 * Handles pre-action backups for dbstate.
 *
 * - Offers to trigger a backup and launches the native dump tool (mysqldump/pg_dump).
 * - Manages simple retention/rotation of generated files.
 */
class BackupManager
{
    /**
     * Ask the user if a backup should run and execute it when accepted.
     * @param Command $io   Console I/O helper
     * @param string  $context Optional label for the prompt
     * @return string|null  Backup file path or null
     */
    public static function promptAndBackup(Command $io, string $context = ''): ?string
    {
        $shouldPrompt = (bool) ConfigHelper::get('backup.prompt', true);
        if (!$shouldPrompt) { return null; }

        $msg = "➡️  Do you want to back up the database before applying changes" . ($context !== '' ? " ({$context})" : '') . '?';
        if (ConsoleUx::confirm($io, $msg, true)) {
            return self::backup($io);
        }
        return null;
    }

    /**
     * Execute a database backup using the current driver.
     * @param Command $io Console I/O helper
     * @return string|null Path to the generated dump
     * @throws \RuntimeException When the user refuses to continue without a backup
     */
    public static function backup(Command $io): ?string
    {
        ConsoleUx::heading($io, 'Database backup', 'info', '💾');
        $dir = (string) ConfigHelper::get('backup.dir', DbStatePathHelper::packagePath('database/dbstate/backups'));
        File::ensureDirectoryExists($dir);

        $conn = DB::connection();
        $driver = $conn->getDriverName();
        $db = $conn->getDatabaseName();
        $host = $conn->getConfig('host');
        $port = $conn->getConfig('port');
        $user = $conn->getConfig('username');
        $pass = $conn->getConfig('password');

        $ts = now()->format('Ymd_His');
        $base = 'backup_' . $db . '_' . $ts;
        $keep = (int) ConfigHelper::get('backup.keep', 3);

        $preferred = (string) ConfigHelper::get('backup.method', 'auto');

        // Try native dump (no schema fallback per request)
        $path = null;
        if ($driver === 'mysql') {
            $path = self::dumpMysql($io, $dir, $base, $host, $port, $user, $pass, $db);
        } elseif ($driver === 'pgsql') {
            $path = self::dumpPostgres($io, $dir, $base, $host, $port, $user, $pass, $db);
        } else {
            ConsoleUx::status($io, '🟥', 'Database driver not supported for backups: ' . $driver, 'error');
        }

        $attempts = 1;
        while (!$path) {
            ConsoleUx::status($io, '🟥', "Backup failed through the native tool (attempt {$attempts})", 'error');
            ConsoleUx::bullet($io, "💡 Tip: you can run a manual backup with your database user", 'line');
            if ($driver === 'mysql') {
                $hint = 'mysqldump -h ' . ($host ?: '<host>')
                    . ($port ? ' -P ' . $port : '')
                    . ' -u ' . ($user ?: '<user>')
                    . ' -p ' . ($db ?: '<database>') . ' > backup.sql';
                ConsoleUx::bullet($io, 'Example: ' . $hint);
            } elseif ($driver === 'pgsql') {
                $hint = 'PGPASSWORD=<pass> pg_dump'
                    . ($host ? ' -h ' . $host : '')
                    . ($port ? ' -p ' . $port : '')
                    . ($user ? ' -U ' . $user : '')
                    . ' -Fc ' . ($db ?: '<database>') . ' > backup.dump';
                ConsoleUx::bullet($io, 'Example: ' . $hint);
            }

            if (ConsoleUx::confirm($io, '➡️  Would you like to retry the backup now?', true)) {
                $attempts++;
                if ($driver === 'mysql') {
                    $path = self::dumpMysql($io, $dir, $base, $host, $port, $user, $pass, $db);
                } elseif ($driver === 'pgsql') {
                    $path = self::dumpPostgres($io, $dir, $base, $host, $port, $user, $pass, $db);
                } else {
                    break;
                }
                continue;
            }

            // Ask to proceed without backup
            if (ConsoleUx::confirm($io, '➡️  Continue without a backup?', false)) {
                ConsoleUx::status($io, '🟨', 'Warning: continuing without a backup', 'warn');
                return null;
            }

            // Abort the operation by throwing
            throw new \RuntimeException('Backup required but not completed. Aborting.');
        }

        self::rotate($io, $dir, $keep);
        ConsoleUx::status($io, '🟢', 'Backup created: ' . $path, 'info');
        return $path;
    }

    /**
     * Dump MySQL via mysqldump.
     * @return string|null Generated file path
     */
    private static function dumpMysql(Command $io, string $dir, string $base, $host, $port, $user, $pass, $db): ?string
    {
        $outfile = $dir . DIRECTORY_SEPARATOR . $base . '.sql';
        $h = escapeshellarg((string) $host);
        $P = $port ? (' -P ' . escapeshellarg((string) $port)) : '';
        $u = $user ? (' -u ' . escapeshellarg((string) $user)) : '';
        // For password, prefer env var to avoid exposure in args
        $pwdPrefix = '';
        if ($pass !== null && $pass !== '') {
            $pwdPrefix = 'MYSQL_PWD=' . escapeshellarg((string) $pass) . ' ';
        }
        $dbArg = escapeshellarg((string) $db);
        $cmd = $pwdPrefix . 'mysqldump -h ' . $h . $P . $u . ' --routines --events --triggers --single-transaction ' . $dbArg . ' > ' . escapeshellarg($outfile);

        $exit = self::system($cmd);
        if ($exit === 0 && File::exists($outfile) && File::size($outfile) > 0) {
            return $outfile;
        }
        ConsoleUx::status($io, '🟨', 'mysqldump unavailable or failed', 'warn');
        // clean up empty file if any
        if (File::exists($outfile) && File::size($outfile) === 0) { File::delete($outfile); }
        return null;
    }

    /**
     * Dump PostgreSQL via pg_dump.
     * @return string|null Generated file path
     */
    private static function dumpPostgres(Command $io, string $dir, string $base, $host, $port, $user, $pass, $db): ?string
    {
        $outfile = $dir . DIRECTORY_SEPARATOR . $base . '.sql';
        $env = '';
        if ($pass !== null && $pass !== '') {
            $env = 'PGPASSWORD=' . escapeshellarg((string) $pass) . ' ';
        }
        $h = $host ? (' -h ' . escapeshellarg((string) $host)) : '';
        $p = $port ? (' -p ' . escapeshellarg((string) $port)) : '';
        $U = $user ? (' -U ' . escapeshellarg((string) $user)) : '';
        $dbArg = escapeshellarg((string) $db);
        $cmd = $env . 'pg_dump' . $h . $p . $U . ' -Fc ' . $dbArg . ' > ' . escapeshellarg($outfile);

        $exit = self::system($cmd);
        if ($exit === 0 && File::exists($outfile) && File::size($outfile) > 0) {
            return $outfile;
        }
        ConsoleUx::status($io, '🟨', 'pg_dump unavailable or failed', 'warn');
        if (File::exists($outfile) && File::size($outfile) === 0) { File::delete($outfile); }
        return null;
    }

    /**
     * Execute a shell command and return its exit code.
     * @param string $cmd
     * @return int Exit code
     */
    private static function system(string $cmd): int
    {
        // Run command in shell to allow redirection
        $descriptorSpec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        if (class_exists(\Tests\Support\Fakes\FakeBackupProcess::class)) {
            return \Tests\Support\Fakes\FakeBackupProcess::run($cmd);
        }
        $proc = proc_open(['/bin/sh', '-c', $cmd], $descriptorSpec, $pipes, base_path());
        if (!\is_resource($proc)) { return 1; }
        // Close pipes
        foreach ($pipes as $p) { if (\is_resource($p)) { fclose($p); } }
        return proc_close($proc);
    }

    /**
     * Keep only the N most recent backups.
     * @param Command $io
     * @param string  $dir
     * @param int     $keep Number of files to keep
     */
    private static function rotate(Command $io, string $dir, int $keep): void
    {
        try {
            $entries = [];
            foreach (File::glob($dir . DIRECTORY_SEPARATOR . '*') as $path) {
                $entries[] = [
                    'path' => $path,
                    'mtime' => @filemtime($path) ?: 0,
                ];
            }
            if (count($entries) <= $keep) { return; }
            // Newest first
            usort($entries, function ($a, $b) { return $b['mtime'] <=> $a['mtime']; });
            $toDelete = array_slice($entries, $keep);
            foreach ($toDelete as $e) {
                $p = $e['path'];
                if (is_dir($p)) { File::deleteDirectory($p); } else { File::delete($p); }
            }
        } catch (\Throwable $_) {
            // rotation best-effort
        }
    }
}
