<?php

namespace InovXapp\DBState\Internal;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Schema;
use InovXapp\DBState\Internal\BackupManager as Backup;

/**
 * Orchestrates startup hooks and the dbstate action flow.
 *
 * - Extension point to handle pending actions (future use).
 * - Checking/initializing `dbstate_actions` now happens during sync/apply steps.
 */
class ActionSyncOrchestrator
{
    /**
     * Local startup hook (placeholder, spec/table handled elsewhere).
     * @param Command $io Console output helper
     */
    public function onStartupLocal(Command $io): void
    {
        // Check moved elsewhere: now handled during sync/apply.
    }

    /**
     * Production startup hook (same logic, prod only).
     * @param Command $io Console output helper
     */
    public function onStartupProd(Command $io): void
    {
        if (!App::environment('production')) { return; }
        // Check moved elsewhere: now handled during sync/apply.
    }

    /**
     * Handle pending actions (currently a placeholder).
     * @param Command $io Console output helper
     * @param array<int,array> $pendingActions Normalized actions
     */
    public function handlePending(Command $io, array $pendingActions): void
    {
        // Simplified: no local/prod store handling; pending actions are managed via versioned files.
        // This hook is kept for compatibility and future extensions.
    }
}
