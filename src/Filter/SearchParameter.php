<?php

namespace Mibtech\FoundryBundle\Filter;

use ApiPlatform\Doctrine\Orm\Filter\FreeTextQueryFilter;
use ApiPlatform\Doctrine\Orm\Filter\OrFilter;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Metadata\QueryParameter;

/** A free-text search that leaves out the fields the user cannot read, instead of refusing the request. */
final class SearchParameter extends QueryParameter
{
    /** @param list<string> $properties */
    public function __construct(array $properties)
    {
        foreach ($properties as $property) {
            if (str_contains($property, '.')) {
                throw new \LogicException(\sprintf('SearchParameter checks the read rule of the resource\'s own fields only, not "%s".', $property));
            }
        }

        parent::__construct(
            provider: SearchParameterProvider::class,
            filter: new FreeTextQueryFilter(new OrFilter(new PartialSearchFilter())),
            properties: $properties,
        );
    }
}
