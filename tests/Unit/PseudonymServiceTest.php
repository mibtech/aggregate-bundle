<?php

namespace Mibtech\FoundryBundle\Tests\Unit;

use Mibtech\FoundryBundle\Sensitivity\PseudonymService;
use PHPUnit\Framework\TestCase;

final class PseudonymServiceTest extends TestCase
{
    public function testAPseudonymIsStableAndDependsOnTheKey(): void
    {
        $pseudonym = new PseudonymService('key-one')->pseudonymize('value');

        self::assertMatchesRegularExpression('/^psu_[A-Za-z0-9_-]{12}$/', $pseudonym);
        self::assertSame($pseudonym, new PseudonymService('key-one')->pseudonymize('value'));
        self::assertNotSame($pseudonym, new PseudonymService('key-two')->pseudonymize('value'));
    }

    public function testAMissingKeyFailsOnUseNotAtBoot(): void
    {
        $pseudonyms = new PseudonymService(null);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('FOUNDRY_PSEUDONYM_KEY');
        $pseudonyms->pseudonymize('value');
    }
}
