<?php

namespace InovXapp\DBState\Commands;

use Illuminate\Console\Command;
use function Laravel\Prompts\select;
use InovXapp\DBState\Services\CheckDiffService;
use InovXapp\DBState\Services\ImportDbService;
use InovXapp\DBState\Services\RunActionsService;
use InovXapp\DBState\Services\RestoreTableService;
use InovXapp\DBState\Services\ModelTableAuditService;
use InovXapp\DBState\Internal\ActionSyncOrchestrator;
use InovXapp\DBState\Internal\ConsoleUx;

class CommandMenu extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */

    // HOW TO USE
    // php artisan dbstate
    protected $signature = 'dbstate {--compact : Enable compact output for verbose services} {--with-package-tables : Include package tables in CheckDiff results}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Regroup all DBState Command';

    /**
     * Execute the console command.
     */
    public function handle()
    {

        // TODO
        // TODO
        // TODO

        // Startup orchestration hooks (ensure actions table/spec)
        $orch = new ActionSyncOrchestrator();
        $orch->onStartupProd($this);
        $orch->onStartupLocal($this);

        $compact = (bool) $this->option('compact');
        $includePackages = (bool) $this->option('with-package-tables');

        $choix = select(
            label: 'What would you like to do with DBState?',
            options: [

                'checkdiff'    => '1/5 - CheckDiff - Check diff between DBState table and DB, then plan actions',
                'runactions'   => '2/5 - RunActions - Apply pending action files (migration-like) to the database',
                'importdb'     => '3/5 - ImportMyDB - Create all DBState table from your DB',
                'auditmodels'  => '4/5 - AuditModels - Detect DB tables without Laravel models and $cast missing (TableFromPackage, $cast)',
                'restore'      => '5/5 - RestoreTable',

                'exit' => 'Exit DBState',
            ],
            // default: 'production',

        );


        // Gestion du choix de sortie
        if ($choix === 'exit') {
            ConsoleUx::status($this, '👋', 'Leaving DBState');
            return Command::SUCCESS;
        }

        if ($choix === 'checkdiff') {
            (new CheckDiffService($this, $compact, $includePackages))->run();
        } elseif ($choix === 'runactions') {
            (new RunActionsService($this))->run();
        } elseif ($choix === 'importdb') {
            (new ImportDbService($this))->run();
        } elseif ($choix === 'restore') {
            $table = $this->ask('What is the table name?');
            $filePath = $this->ask('Path to the .sql file to restore?');
            (new RestoreTableService($this))->run($table, $filePath);
        } elseif ($choix === 'auditmodels') {
            (new ModelTableAuditService($this))->run();
        } else {
            ConsoleUx::status($this, '🟥', "Command '{$choix}' not recognized.", 'error');
        }

    }


}
