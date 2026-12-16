<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures\Entity;

use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use Doctrine\ORM\Mapping as ORM;
use Mibtech\FoundryBundle\Filter\IriTreeFilter;
use Symfony\Component\Serializer\Attribute\Groups;

#[ORM\Entity]
#[GetCollection(
    security: "is_granted('ROLE_USER')",
    normalizationContext: ['groups' => ['item:read']],
    parameters: [
        'model.category' => new QueryParameter(filter: new IriTreeFilter(), description: 'The category, as an IRI. The categories below it are included.'),
        'place' => new QueryParameter(filter: new IriTreeFilter(parent: 'container')),
        'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['name']),
    ],
)]
#[Get(security: "is_granted('ROLE_USER')", normalizationContext: ['groups' => ['item:read']])]
class Item
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\Column]
        #[Groups(['item:read'])]
        public string $name,
        #[ORM\ManyToOne]
        public ?ItemModel $model = null,
        #[ORM\ManyToOne]
        public ?Place $place = null,
    ) {
    }
}
