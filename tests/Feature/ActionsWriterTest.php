<?php

namespace InovXapp\DBState\Tests\Feature;

use InovXapp\DBState\Support\Internal\ConfigHelper;
use InovXapp\DBState\Support\Services\CheckDiffHelpers;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ActionsWriterTest extends TestCase
{
    private string $sandboxDir;
    private \ReflectionProperty $configProp;
    private ?array $originalConfig;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sandboxDir = storage_path('framework/testing/dbstate_actions');
        File::deleteDirectory($this->sandboxDir);
        File::makeDirectory($this->sandboxDir, 0775, true, true);

        $ref = new \ReflectionClass(ConfigHelper::class);
        $this->configProp = $ref->getProperty('cache');
        $this->configProp->setAccessible(true);
        $this->originalConfig = $this->configProp->getValue();

        $defaultsMethod = $ref->getMethod('defaults');
        $defaultsMethod->setAccessible(true);
        $cfg = $defaultsMethod->invoke(null);
        $cfg['actions_dir'] = $this->sandboxDir;
        $cfg['base_dir'] = $this->sandboxDir;
        $this->configProp->setValue($cfg);
    }

    protected function tearDown(): void
    {
        if (isset($this->configProp)) {
            $this->configProp->setValue($this->originalConfig);
        }
        File::deleteDirectory($this->sandboxDir);
        parent::tearDown();
    }

    public function testWritePendingActionsCreatesOneFilePerAction(): void
    {
        $actions = [
            ['AddColumn', 'foo', 'bar', ['integer']],
            ['DeleteColumn', 'foo', 'legacy_flag'],
        ];

        $written = CheckDiffHelpers::writePendingActions($actions);

        $this->assertCount(2, $written, 'expected one file per action');
        foreach ($written as $path) {
            $this->assertFileExists($path);
            $payload = include $path;
            $this->assertIsArray($payload);
            $this->assertArrayHasKey('actions', $payload);
            $this->assertCount(1, $payload['actions'], 'each file should contain a single action');
        }
    }
}
