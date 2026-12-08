<?php

namespace Tests\Unit;

use App\Support\CurrencyParser;
use PHPUnit\Framework\TestCase;

class CurrencyParserTest extends TestCase
{
    public function test_parses_venezuelan_and_us_formats_accurately(): void
    {
        $this->assertSame('1500', CurrencyParser::clean('1.500'));
        $this->assertSame('2500', CurrencyParser::clean('2.500'));
        $this->assertSame('1200', CurrencyParser::clean('1.200'));
        $this->assertSame('752716.80', CurrencyParser::clean('Bs. 752.716,80'));
        $this->assertSame('1500.00', CurrencyParser::clean('1,500.00'));
        $this->assertSame('450.50', CurrencyParser::clean('450.50'));
        $this->assertSame('150.5', CurrencyParser::clean('150.5'));
        $this->assertSame('935.4319', CurrencyParser::clean('935,4319', false));
        $this->assertSame('935.4319', CurrencyParser::clean('935.4319', false));
        $this->assertSame('1.250', CurrencyParser::clean('1.250', false));
        $this->assertNull(CurrencyParser::clean(''));
        $this->assertNull(CurrencyParser::clean(null));
    }
}
