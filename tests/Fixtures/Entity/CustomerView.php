<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures\Entity;

use ApiPlatform\Doctrine\Orm\State\Options;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\GetCollection;
use Mibtech\FoundryBundle\Filter\SearchParameter;

/** A resource read from the Customer entity through `stateOptions`, served as plain JSON: JSON-LD would need an IRI for each item. */
#[GetCollection(
    formats: ['json' => ['application/json']],
    security: "is_granted('ROLE_USER')",
    stateOptions: new Options(entityClass: Customer::class),
    parameters: ['q' => new SearchParameter(['name', 'segment', 'region.name', 'country'])],
)]
final class CustomerView
{
    public string $name = '';

    public ?string $segment = null;

    public ?Region $region = null;

    // Customer::$country has no rule: this one is the resource's own.
    #[ApiProperty(security: "is_granted('ROLE_ADMIN')")]
    public ?string $country = null;
}
