<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures\Entity;

use ApiPlatform\Metadata\GetCollection;
use Mibtech\FoundryBundle\Tests\Fixtures\Extension\OutageProvider;

#[GetCollection(security: "is_granted('ROLE_USER')", provider: OutageProvider::class)]
final class Outage
{
    public ?int $id = null;
}
