<?php

namespace InovXapp\DBState\Tests\Unit;

use InovXapp\DBState\Support\Services\ImportDbHelpers;
use Tests\TestCase;

class ImportDbHelpersTest extends TestCase
{
    public function testReadableStringPrefersSingleQuotesWhenSafe(): void
    {
        $this->assertSame("'hello world'", ImportDbHelpers::readableString('hello world'));
    }

    public function testReadableStringEscapesDoubleQuotesOnlyWhenNeeded(): void
    {
        $this->assertSame("'{\"nu\":1}'", ImportDbHelpers::readableString('{"nu":1}'));
        $this->assertSame("\"a'bc\"", ImportDbHelpers::readableString("a'bc"));
    }

    public function testRenderValueHandlesAssociativeArrays(): void
    {
        $value = ['enum' => ['draft', 'sent']];
        $rendered = ImportDbHelpers::renderValue($value);
        $this->assertSame("['enum' => ['draft', 'sent']]", $rendered);
    }
}
