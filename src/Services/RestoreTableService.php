<?php

namespace InovXapp\DBState\Services;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InovXapp\DBState\Internal\ConsoleUx;

/**
 * Service: restore a table from an SQL file using the native client.
 */
class RestoreTableService
{
    private Command $io;

    /**
     * @param Command $io I/O console
     */
    public function __construct(Command $io)
    {
        $this->io = $io;
    }

    /**
     * Restore a table from a .sql file via mysql/psql depending on the driver.
     * @param string $table    Table name (display)
     * @param string $filePath SQL file path
     * @return void
     */
    public function run(string $table, string $filePath): void
    {
        // Ensure file exists
        if (!file_exists($filePath)) {
            ConsoleUx::status($this->io, '🟥', "File '{$filePath}' not found.", 'error');
            return;
        }
        // Grab the active connection config
        $conn = DB::connection();
        $driver = $conn->getDriverName();
        $dbName = (string) $conn->getDatabaseName();
        $host   = (string) ($conn->getConfig('host') ?? '127.0.0.1');
        $port   = (string) ($conn->getConfig('port') ?? '');
        $user   = (string) ($conn->getConfig('username') ?? '');
        $pass   = (string) ($conn->getConfig('password') ?? '');

        // Build the command based on the driver
        $cmd = null;
        if ($driver === 'mysql') {
            $pwdPrefix = $pass !== '' ? ('MYSQL_PWD=' . escapeshellarg($pass) . ' ') : '';
            $h = ' -h ' . escapeshellarg($host);
            $P = $port !== '' ? (' -P ' . escapeshellarg($port)) : '';
            $u = $user !== '' ? (' -u ' . escapeshellarg($user)) : '';
            $dbArg = ' ' . escapeshellarg($dbName) . ' ';
            $cmd = $pwdPrefix . 'mysql' . $h . $P . $u . $dbArg . '< ' . escapeshellarg($filePath);
        } elseif ($driver === 'pgsql') {
            $pwdPrefix = $pass !== '' ? ('PGPASSWORD=' . escapeshellarg($pass) . ' ') : '';
            $h = $host !== '' ? (' -h ' . escapeshellarg($host)) : '';
            $p = $port !== '' ? (' -p ' . escapeshellarg($port)) : '';
            $U = $user !== '' ? (' -U ' . escapeshellarg($user)) : '';
            $d = $dbName !== '' ? (' -d ' . escapeshellarg($dbName)) : '';
            // Use -f to run the file
            $cmd = $pwdPrefix . 'psql' . $h . $p . $U . $d . ' -f ' . escapeshellarg($filePath);
        } else {
            ConsoleUx::status($this->io, '🟥', 'Database driver not supported for restoration: ' . $driver, 'error');
            return;
        }

        $code = $this->runShellCommand($cmd);
        if ($code === -1) {
            ConsoleUx::status($this->io, '🟥', 'Unable to start the restore process.', 'error');
            return;
        }

        if ($code === 0) {
            ConsoleUx::status($this->io, '🟢', "Table '{$table}' restored from '{$filePath}'.", 'info');
        } else {
            ConsoleUx::status($this->io, '🟥', "Failed to restore '{$table}'. Check the configuration and SQL file.", 'error');
        }
    }

    private function runShellCommand(string $cmd): int
    {
        if (class_exists(\Tests\Support\Fakes\FakeRestoreProcess::class)) {
            return \Tests\Support\Fakes\FakeRestoreProcess::run($cmd);
        }

        $descriptorSpec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open(['/bin/sh', '-c', $cmd], $descriptorSpec, $pipes, base_path());
        if (!\is_resource($proc)) {
            return -1;
        }
        foreach ($pipes as $p) { if (\is_resource($p)) { fclose($p); } }
        return proc_close($proc);
    }
}
