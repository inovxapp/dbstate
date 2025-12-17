<?php

namespace Tests\Unit\DbState;

use InovXapp\DBState\Internal\ConsoleUx;
use Tests\Support\Fakes\FakeConsoleCommand;
use Tests\TestCase;

class ConsoleUxTest extends TestCase
{
    public function test_heading_formats_with_spacing(): void
    {
        $cmd = new FakeConsoleCommand();
        ConsoleUx::heading($cmd, 'Analysis', 'info', '🔍');

        $this->assertSame('=== 🔍  Analysis ===', $cmd->infoMessages[0]);
    }

    public function test_status_uses_badge_spacing(): void
    {
        $cmd = new FakeConsoleCommand();
        ConsoleUx::status($cmd, '🟢', 'Operation complete');

        $this->assertSame('🟢  Operation complete', $cmd->infoMessages[0]);
    }

    public function test_spacer_adds_blank_lines(): void
    {
        $cmd = new FakeConsoleCommand();
        ConsoleUx::spacer($cmd, 2);

        $this->assertSame('', $cmd->lines[0]);
        $this->assertSame('', $cmd->lines[1]);
    }

    public function test_summary_outputs_heading_and_bullets(): void
    {
        $cmd = new FakeConsoleCommand();
        ConsoleUx::summary($cmd, [
            ConsoleUx::badge('🟢', 'OK'),
            ConsoleUx::badge('🟧', 'Heads-up'),
        ], '🧾');

        $this->assertSame('=== 🧾  Summary ===', $cmd->infoMessages[0]);
        $this->assertSame('  • 🟢  OK', $cmd->infoMessages[1]);
        $this->assertSame('  • 🟧  Heads-up', $cmd->infoMessages[2]);
        $this->assertEmpty($cmd->lines);
    }
}
