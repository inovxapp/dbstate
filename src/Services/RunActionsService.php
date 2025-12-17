<?php

namespace InovXapp\DBState\Services;

use InovXapp\DBState\Internal\ActionsManager as AM;
use InovXapp\DBState\Internal\BackupManager as Backup;
use InovXapp\DBState\Support\Services\RunActionsHelpers;
use InovXapp\DBState\Support\Internal\ConfigHelper;
use InovXapp\DBState\Internal\ConsoleUx;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Service: apply pending dbstate action files and log the execution.
 */
class RunActionsService
{
    private Command $io;
    private bool $forceYes;

    public function __construct(Command $io, bool $forceYes = false)
    {
        $this->io = $io;
        $this->forceYes = $forceYes;
    }

    /**
     * Apply the scheduled actions.
     */
    public function run(): int
    {
        ConsoleUx::heading($this->io, 'Apply actions', 'info', '⚙️');
        $files = AM::list();
        if (empty($files)) {
            ConsoleUx::status($this->io, '🟨', 'No action file found.', 'info');
            return Command::SUCCESS;
        }

        $actionsTable = (string) ConfigHelper::get('actions_table', 'dbstate_actions');
        $specFileName = (string) ConfigHelper::get('table_spec_file', 'dbstate_actions.dbstate.php');

        if (!Schema::hasTable($actionsTable)) {
            ConsoleUx::status($this->io, '🟨', "Table '{$actionsTable}' is missing. It tracks applied actions.", 'warn');
            if (!ConsoleUx::confirm($this->io, "➡️  Create the table and {$specFileName} now?", true)) {
                ConsoleUx::status($this->io, '🟥', 'Creation cancelled. Cannot continue without this table.', 'error');
                return Command::SUCCESS;
            }
            $path = AM::ensureActionsSpec();
            if ($path) {
                ConsoleUx::status($this->io, '🟢', '.dbstate generated for ' . $actionsTable . ': ' . $path, 'info');
            }
            AM::ensureActionsTable();
            ConsoleUx::status($this->io, '🟢', 'Database table created: ' . $actionsTable, 'info');
        }

        if (!Schema::hasColumn($actionsTable, 'name')) {
            Schema::table($actionsTable, function ($table) {
                $table->string('name', 191)->nullable()->after('action_uid');
            });
            ConsoleUx::status($this->io, '🟢', "Column 'name' added to {$actionsTable}", 'info');
        }

        $applied = DB::table($actionsTable)->pluck('action_uid')->all();
        $appliedSet = array_flip($applied);

        $pending = array_values(array_filter($files, fn($f) => !isset($appliedSet[$f['id']])));
        if (empty($pending)) {
            ConsoleUx::status($this->io, '🟩', 'No pending action: everything is synchronized.', 'info');
            return Command::SUCCESS;
        }

        ConsoleUx::heading($this->io, 'Pending actions', 'info', '🗂️');
        ConsoleUx::status($this->io, '🟧', sprintf('%d action set(s) to apply', count($pending)), 'info');
        foreach ($pending as $cs) {
            $label = $cs['name'] ?? basename($cs['path']) ?? $cs['id'];
            ConsoleUx::bullet($this->io, "{$label} — " . count($cs['actions']) . ' action(s)');
        }

        if (!$this->forceYes) {
            if (!ConsoleUx::confirm($this->io, '➡️  Apply all action sets?', true)) {
                ConsoleUx::status($this->io, '🟨', 'Application cancelled.', 'warn');
                return Command::SUCCESS;
            }
        }

        // Offer backup before applying any DB modifications
        Backup::promptAndBackup($this->io);

        $appliedSets = 0;
        $totalActions = 0;
        foreach ($pending as $cs) {
            $label = $cs['name'] ?? basename($cs['path']) ?? $cs['id'];
            ConsoleUx::status($this->io, '⚙️', 'Applying ' . $label . ' ...', 'info');
            try {
                RunActionsHelpers::applyActions($this->io, $cs['actions']);
                DB::table($actionsTable)->insert([
                    'action_uid' => $cs['id'],
                    'name' => $label,
                    'applied_at' => now(),
                ]);
                $appliedSets++;
                $totalActions += count($cs['actions']);
                ConsoleUx::status($this->io, '🟢', 'Action set applied: ' . $label, 'info');
            } catch (\Throwable $e) {
                ConsoleUx::status($this->io, '🟥', 'Failed on ' . $label . ': ' . $e->getMessage(), 'error');
                ConsoleUx::bullet($this->io, '💡 Check the last applied file and fix the database if needed.');
                return Command::FAILURE;
            }
        }

        if ($appliedSets > 0) {
            ConsoleUx::summary($this->io, [
                ConsoleUx::badge('🟢', "{$appliedSets} action set(s) applied"),
                ConsoleUx::badge('🗃️', "{$totalActions} action(s) executed"),
            ], '🏁');
        }

        return Command::SUCCESS;
    }
}
