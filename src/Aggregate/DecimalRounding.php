<?php

namespace Mibtech\AggregateBundle\Aggregate;

final class DecimalRounding
{
    public static function halfAwayFromZero(string $decimal, int $scale): string
    {
        if (1 !== preg_match('/^(-?)(\d*)(?:\.(\d*))?$/', trim($decimal), $parts)) {
            return number_format((float) $decimal, $scale, '.', '');
        }
        $sign = $parts[1];
        $integer = '' === $parts[2] ? '0' : $parts[2];
        $fraction = str_pad($parts[3] ?? '', $scale + 1, '0');

        $digits = $integer.substr($fraction, 0, $scale);
        if ((int) $fraction[$scale] >= 5) {
            $digits = self::incremented($digits);
        }
        $digits = str_pad(ltrim($digits, '0'), $scale + 1, '0', \STR_PAD_LEFT);

        $whole = substr($digits, 0, \strlen($digits) - $scale);
        $rounded = 0 === $scale ? $whole : $whole.'.'.substr($digits, -$scale);

        return 1 === preg_match('/^[0.]+$/', $rounded) ? $rounded : $sign.$rounded;
    }

    private static function incremented(string $digits): string
    {
        for ($i = \strlen($digits) - 1; $i >= 0; --$i) {
            if ('9' !== $digits[$i]) {
                return substr($digits, 0, $i).((int) $digits[$i] + 1).str_repeat('0', \strlen($digits) - $i - 1);
            }
        }

        return '1'.str_repeat('0', \strlen($digits));
    }
}
