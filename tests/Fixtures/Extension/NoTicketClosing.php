<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures\Extension;

use Mibtech\FoundryBundle\Chat\Extension\WriteExclusionProviderInterface;

final class NoTicketClosing implements WriteExclusionProviderInterface
{
    public const string REASON = 'a ticket is closed at the support desk';

    public function exclusions(): array
    {
        return ['tickets.close' => self::REASON];
    }
}
