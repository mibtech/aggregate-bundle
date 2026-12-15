<?php

namespace Mibtech\AggregateBundle\Tests\Unit;

use Mibtech\AggregateBundle\Aggregate\DecimalRounding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DecimalRoundingTest extends TestCase
{
    /** @return iterable<string, array{string, int, string}> */
    public static function cases(): iterable
    {
        yield 'six decimals down' => ['1255208075.878715', 2, '1255208075.88'];
        yield 'trailing zeros' => ['10062114.780000', 2, '10062114.78'];
        yield 'half up' => ['0.125', 2, '0.13'];
        yield 'half away from zero, negative' => ['-0.125', 2, '-0.13'];
        yield 'below half' => ['7991659.970004', 2, '7991659.97'];
        yield 'carry through the integer part' => ['999.995', 2, '1000.00'];
        yield 'negative carry' => ['-9.999', 2, '-10.00'];
        yield 'shorter than the scale' => ['12.5', 2, '12.50'];
        yield 'integer string' => ['42', 2, '42.00'];
        yield 'negative zero stays unsigned' => ['-0.001', 2, '0.00'];
        yield 'scale zero' => ['2.5', 0, '3'];
        yield 'scale three kept' => ['1.234', 3, '1.234'];
        yield 'scale fifteen kept' => ['0.025000000000000', 15, '0.025000000000000'];
        yield 'no integer digit' => ['.5', 0, '1'];
    }

    #[DataProvider('cases')]
    public function testRoundsTheDigitsHalfAwayFromZero(string $value, int $scale, string $expected): void
    {
        self::assertSame($expected, DecimalRounding::halfAwayFromZero($value, $scale));
    }
}
