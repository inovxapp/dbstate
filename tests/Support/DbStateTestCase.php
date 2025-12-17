<?php

namespace Tests\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\Concerns\InteractsWithDbStateConfig;
use Tests\Support\Fakes\FakeConsoleCommand;
use Tests\TestCase;

abstract class DbStateTestCase extends TestCase
{
    use InteractsWithDbStateConfig;

    protected string $dbStateRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dbStateRoot = sys_get_temp_dir() . '/dbstate-tests/' . Str::uuid();
        $this->useTemporaryDbStateRoot($this->dbStateRoot);
    }

    protected function tearDown(): void
    {
        $this->resetDbStateConfig();
        if (is_dir($this->dbStateRoot)) {
            File::deleteDirectory($this->dbStateRoot);
        }
        parent::tearDown();
    }

    protected function makeConsoleCommand(array $confirmResponses = []): FakeConsoleCommand
    {
        return new FakeConsoleCommand($confirmResponses);
    }

    protected function createSpecFile(string $table, array $desiredState, bool $package = false): string
    {
        $dir = $package
            ? $this->dbStateRoot . '/tables/from_packages'
            : $this->dbStateRoot . '/tables';

        File::ensureDirectoryExists($dir);

        $export = var_export($desiredState, true);
        $contents = <<<PHP
<?php

\$TableName = '{$table}';
\$DesiredTableState = {$export};

PHP;
        $path = $dir . '/' . $table . '.dbstate.php';
        File::put($path, $contents);

        return $path;
    }
}
