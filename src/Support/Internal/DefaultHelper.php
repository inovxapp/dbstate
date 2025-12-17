<?php

namespace InovXapp\DBState\Support\Internal;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\App;
// Simplified: local/prod action store removed; helper focuses on generic utilities.

/**
 * dbstate utilities: excluded tables, action normalization, similarity helpers, etc.
 */
class DefaultHelper
{
    private static ?array $excludedCache = null;
    /**
     * Return the list of tables that dbstate must exclude.
     * Merge project config when available, otherwise fall back to defaults.
     * @return array<int,string>
     */
    public static function excludedTables(): array
    {
        $default = [
            'migrations', 'failed_jobs', 'password_resets', 'password_reset_tokens',
            'jobs', 'job_batches', 'cache', 'cache_locks', 'sessions', 'personal_access_tokens',
            'telescope_entries', 'telescope_entries_tags', 'telescope_monitoring',
            'pulse_entries', 'pulse_aggregates', 'pulse_values', 'pulse_monitored_jobs',
            'permissions', 'roles', 'model_has_permissions', 'model_has_roles', 'role_has_permissions',
            'webhook_calls',
        ];

        $list = ConfigHelper::get('packages_tables');
        if (is_array($list) && !empty($list)) {
            $norm = array_unique(array_map(static function ($t) { return strtolower((string)$t); }, $list));
            return $norm ?: $default;
        }
        return $default;
    }

    /**
     * Filter excluded tables out of a list (case-insensitive comparison).
     * @param array<int,string> $tables
     * @return array<int,string>
     */
    public static function filterTables(array $tables): array
    {
        $ex = array_flip(self::excludedTables());
        $out = [];
        foreach ($tables as $t) {
            $name = strtolower((string)$t);
            if (!isset($ex[$name])) { $out[] = $t; }
        }
        return array_values($out);
    }

    /**
     * Tell whether a table is marked as excluded (provided by a package).
     */
    public static function isExcludedTable(string $table): bool
    {
        if (self::$excludedCache === null) {
            self::$excludedCache = array_flip(self::excludedTables());
        }
        return isset(self::$excludedCache[strtolower($table)]);
    }

    public static function resetExclusionCache(): void
    {
        self::$excludedCache = null;
    }

    // writeActionsLocal removed in simplified workflow (versioned files only)

    // Old export logic removed in the simplified workflow

    /**
     * Read an Actions_*.php file and normalize entries to ['id'=>..., 'action'=>[...]]
     */
    // loadActionsFile removed in simplified workflow

    /**
     * Return a normalized entry: ['id' => <hash>, 'action' => [ ... ]]
     */
    /**
     * Normalize any input action to ['id'=>..., 'cid'=>..., 'action'=>[...]].
     * @param array $act Raw action (list/assoc)
     * @return array{id:string,cid:string,action:array}
     */
    public static function normalizeAction(array $act): array
    {
        $action = array_values($act);
        $id = self::generateTimestampId();
        return [ 'id' => $id, 'cid' => self::computeContentId($action), 'action' => $action ];
    }

    /**
     * Deterministic ID based on the action content (prevents duplicates).
     * Same content => same ID even after file resets.
     */
    /**
     * Compute a stable content identifier for an action.
     * @param array $action
     * @return string Short CID (base36)
     */
    public static function computeContentId(array $action): string
    {
        // Concatenate in a stable way then hash
        $flat = array_map(function ($v) {
            if ($v === null) return 'null';
            if (is_bool($v)) return $v ? 'true' : 'false';
            if (is_scalar($v)) return (string)$v;
            return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }, array_values($action));

        $base = implode('|', $flat);
        // Take the first 10 hex chars of SHA1 (40 bits) then convert to base36
        $h10  = substr(sha1($base), 0, 10);
        $n    = hexdec($h10); // 40 bits -> int 64-bit OK
        $b36  = strtoupper(base_convert((string)$n, 10, 36));
        return str_pad($b36, 8, '0', STR_PAD_LEFT); // fixed length for deduplication
    }

    /**
     * Readable two-letter abbreviation for an action type.
     * @param string $type
     * @return string
     */
    private static function actionAbbr(string $type): string
    {
        $map = [
            'DeleteTable'   => 'DT',
            'RenameTable'   => 'RT',
            'RenameColumn'  => 'RC',
            'DeleteColumn'  => 'DC',
            'AddColumn'     => 'AC',
            'ModifyColumn'  => 'MC',
            'CreateTable'   => 'CT',
            'RestoreTable'  => 'RS',
            'SyncTable'     => 'ST',
        ];
        if (isset($map[$type])) { return $map[$type]; }
        $t = preg_replace('/[^A-Za-z0-9]/', '', $type);
        $t = strtoupper($t);
        if ($t === '') { return 'AX'; }
        if (strlen($t) === 1) { return $t . 'X'; }
        return substr($t, 0, 2);
    }

    /**
     * Generate a human-readable timestamp ID (UTC second + in-second counter).
     * Format: YYMMDD-HHMMSS-XX (example: 250210-153045-00)
     * @return string
     */
    public static function generateTimestampId(): string
    {
        static $lastSec = null;
        static $seq = 0;

        $sec = time();
        if ($lastSec === $sec) { $seq++; } else { $seq = 0; $lastSec = $sec; }

        $stamp = gmdate('ymd-His', $sec); // YYMMDD-HHMMSS
        $suffix = str_pad((string)$seq, 2, '0', STR_PAD_LEFT);
        return sprintf('%s-%s', $stamp, $suffix);
    }

    /**
     * Write into Actions_prod.php with deduplication by ID and payload.
     */
    // writeActionsProd removed in simplified workflow

    /**
     * Append to actions/Actions_archive.php with deduplication by content and id.
     * Returns the number of entries actually added.
     */
    // writeActionsArchive removed in simplified workflow

    /**
     * Fully clear Actions_local.php (write a file with 'Actions' => []).
     */
    // clearActionsLocal removed in simplified workflow

    /**
     * Remove from Actions_prod.php every entry also present in actions/Actions_archive.php (matching by content).
     * Returns the number of deleted entries.
     */
    // pruneProdUsingArchive removed in simplified workflow

    /**
     * Compress rename chains (table/column) inside Actions_local.php.
     * Example: RenameTable A->B then B->C becomes A->C; same idea for RenameColumn.
     * Returns [removed => int, added => int, changed => bool]
     */
    // compressActionsLocalRenames removed in simplified workflow

    /**
     * Apply rename compression to a normalized list ['id'=>..., 'action'=>[...]].
     * Returns a new normalized list.
     */
    /**
     * Compress table/column rename chains and rewrite the other actions.
     * @param array<int,array{id:string,action:array}> $items
     * @return array<int,array{id:string,action:array}>
     */
    public static function compressRenames(array $items): array
    {
        // 1) Build table rename edges
        $tableEdges = [];
        foreach ($items as $it) {
            $act = $it['action'] ?? [];
            if (($act[0] ?? null) === 'RenameTable' && isset($act[1], $act[2])) {
                $from = (string)$act[1]; $to = (string)$act[2];
                $tableEdges[$from] = $to;
            }
        }

        // Follow the rename chain for a table
        $followTable = function(string $name) use (&$tableEdges): string {
            $seen = [];
            while (isset($tableEdges[$name]) && !isset($seen[$name])) {
                $seen[$name] = true;
                $name = $tableEdges[$name];
            }
            return $name;
        };

        // All names encountered
        $allTableNames = array_unique(array_merge(array_keys($tableEdges), array_values($tableEdges)));
        $finalTableOf = [];
        foreach ($allTableNames as $n) { $finalTableOf[$n] = $followTable($n); }

        // Sources (names never used as destination)
        $targets = array_flip(array_values($tableEdges));
        $tableSources = [];
        foreach ($tableEdges as $src=>$dst) { if (!isset($targets[$src])) { $tableSources[] = $src; } }

        // 2) Update table names used in other actions
        $updatedItems = [];
        foreach ($items as $it) {
            $act = $it['action'];
            $type = $act[0] ?? '';
            if ($type === 'RenameTable') { continue; } // on reconstruit ensuite
            if (isset($act[1]) && is_string($act[1]) && isset($finalTableOf[$act[1]])) {
                $act[1] = $finalTableOf[$act[1]];
            }
            $updatedItems[] = ['id' => self::generateTimestampId(), 'action' => array_values($act)];
        }

        // 3) Column renames per table
        $colEdges = [];
        foreach ($items as $it) {
            $act = $it['action'];
            if (($act[0] ?? '') === 'RenameColumn' && isset($act[1],$act[2],$act[3])) {
                $tbl = isset($finalTableOf[$act[1]]) ? $finalTableOf[$act[1]] : (string)$act[1];
                $colEdges[$tbl] = $colEdges[$tbl] ?? [];
                $colEdges[$tbl][(string)$act[2]] = (string)$act[3];
            }
        }

        $consolidatedColumns = [];
        foreach ($colEdges as $tbl=>$edges) {
            $targets = array_flip(array_values($edges));
            foreach ($edges as $src=>$dst) {
                if (isset($targets[$src])) { continue; } // not a source
                // follow chain src -> ... -> final
                $seen = [];
                $cur = $src;
                while (isset($edges[$cur]) && !isset($seen[$cur])) { $seen[$cur]=true; $cur = $edges[$cur]; }
                if ($cur !== $src) {
                    $consolidatedColumns[] = ['id' => self::generateTimestampId(), 'action' => ['RenameColumn', $tbl, $src, $cur]];
                }
            }
        }

        // 4) Consolidated table renames
        $consolidatedTables = [];
        foreach ($tableSources as $src) {
            $final = $followTable($src);
            if ($final !== $src) {
                $consolidatedTables[] = ['id' => self::generateTimestampId(), 'action' => ['RenameTable', $src, $final]];
            }
        }

        // 5) Merge: table renames, then column renames, then updated actions
        $out = array_merge($consolidatedTables, $consolidatedColumns, $updatedItems);

        // Deduplicate by content
        $seen = [];
        $final = [];
        foreach ($out as $it) {
            $cid = self::computeContentId($it['action']);
            if (isset($seen[$cid])) { continue; }
            $seen[$cid] = true;
            $final[] = $it;
        }

        return $final;
    }

    /**
     * Normalize a SQL type definition to a canonical value for comparison.
     * @param string $type
     * @return string Normalized type
     */
    public static function normalizeTypeForSync(string $type): string
    {
        $t = strtolower(trim($type));
        $t = preg_replace('/\s+/', ' ', $t);
        if (preg_match('/^(varchar)\(/', $t)) { return 'varchar'; }
        if (preg_match('/^char\b/', $t)) { return 'char'; }
        if (preg_match('/^binary\b/', $t)) { return 'binary'; }
        if (preg_match('/^varbinary\b/', $t)) { return 'varbinary'; }
        if (preg_match('/^blob\b/', $t)) { return 'blob'; }
        if (str_starts_with($t, 'bigint')) { return str_contains($t, 'unsigned') ? 'bigint unsigned' : 'bigint'; }
        if (preg_match('/^mediumint\b/', $t)) { return 'mediumint'; }
        if (preg_match('/^smallint\b/', $t)) { return 'smallint'; }
        if (preg_match('/^int\b/', $t)) { return 'int'; }
        if (preg_match('/^tinyint\b/', $t)) { return 'tinyint'; }
        if (preg_match('/^decimal\b/', $t)) { return 'decimal'; }
        if (preg_match('/^double\b/', $t)) { return 'double'; }
        if (preg_match('/^float\b/', $t)) { return 'float'; }
        if (preg_match('/^json\b/', $t)) { return 'json'; }
        if (preg_match('/^enum\b/', $t)) { return 'enum'; }
        if (preg_match('/^set\b/', $t)) { return 'set'; }
        if (preg_match('/^text\b/', $t)) { return 'text'; }
        if (preg_match('/^mediumtext\b/', $t)) { return 'mediumtext'; }
        if (preg_match('/^longtext\b/', $t)) { return 'longtext'; }
        if (preg_match('/^timestamp\b/', $t)) { return 'timestamp'; }
        if (preg_match('/^datetime\b/', $t)) { return 'datetime'; }
        if (preg_match('/^date\b/', $t)) { return 'date'; }
        if (preg_match('/^time\b/', $t)) { return 'time'; }
        if (preg_match('/^year\b/', $t)) { return 'year'; }
        if (preg_match('/^uuid\b/', $t)) { return 'uuid'; }
        if (preg_match('/^geometry\b/', $t)) { return 'geometry'; }
        if (preg_match('/^point\b/', $t)) { return 'point'; }
        if (preg_match('/^linestring\b/', $t)) { return 'linestring'; }
        if (preg_match('/^polygon\b/', $t)) { return 'polygon'; }
        if (preg_match('/^multipoint\b/', $t)) { return 'multipoint'; }
        if (preg_match('/^multilinestring\b/', $t)) { return 'multilinestring'; }
        if (preg_match('/^multipolygon\b/', $t)) { return 'multipolygon'; }
        if (preg_match('/^geometrycollection\b/', $t)) { return 'geometrycollection'; }
        return $t;
    }

    /**
     * Similarity score between two normalized DB columns (0/1/2).
     * @param array $a
     * @param array $b
     * @return int
     */
    public static function columnSimilarityForSync(array $a, array $b): int
    {
        $ta = self::normalizeTypeForSync($a['Type'] ?? '');
        $tb = self::normalizeTypeForSync($b['Type'] ?? '');
        if ($ta !== $tb) { return 0; }
        return (($a['Null'] ?? '') === ($b['Null'] ?? '')) ? 2 : 1;
    }

    /**
     * Jaccard index between two lists (desired vs existing columns).
     * @param array $a
     * @param array $b
     * @return float [0..1]
     */
    public static function jaccardForSync(array $a, array $b): float
    {
        $a = array_unique($a); $b = array_unique($b);
        $i = count(array_intersect($a, $b));
        $u = count(array_unique(array_merge($a, $b)));
        return $u ? $i / $u : 0.0;
    }

    /**
     * Suggest global table renames based on column similarity.
     * @param array<int,string> $extraTables
     * @param array<int,string> $missingTables
     * @param array<string,array<int,string>> $desiredTableCols
     * @return array<int,array{0:string,1:string,2:float}> [old,new,score]
     */
    public static function suggestTableRenamesGlobal(array $extraTables, array $missingTables, array $desiredTableCols): array
    {
        $dbCols = [];
        foreach ($extraTables as $t) { $dbCols[$t] = Schema::hasTable($t) ? Schema::getColumnListing($t) : []; }
        $out = [];
        foreach ($missingTables as $want) {
            $wantCols = $desiredTableCols[$want] ?? [];
            $best = null; $bestScore = 0.0;
            foreach ($extraTables as $old) {
                $score = self::jaccardForSync($wantCols, $dbCols[$old] ?? []);
                if ($score > $bestScore) { $best = $old; $bestScore = $score; }
            }
            if ($best && ($bestScore >= 0.5 || (count($missingTables)===1 && count($extraTables)===1))) {
                $out[] = [$best, $want, $bestScore];
                $extraTables = array_values(array_filter($extraTables, fn($t)=>$t!==$best));
            }
        }
        return $out;
    }
}
