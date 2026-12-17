<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures\Extension;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;

/** @implements ProviderInterface<object> */
final class OutageProvider implements ProviderInterface
{
    public const string INTERNAL = 'SQLSTATE[08006] connection to db-internal.example:5432 failed';

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): never
    {
        throw new \RuntimeException(self::INTERNAL);
    }
}
