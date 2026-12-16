<?php

namespace Mibtech\FoundryBundle\Filter\Validator;

use Symfony\Component\Validator\Constraints as Assert;

#[\Attribute]
final class FilterOperators extends Assert\Compound
{
    /**
     * @param list<string> $operators
     */
    public function __construct(public readonly array $operators, public readonly string $type = 'string')
    {
        parent::__construct();
    }

    protected function getConstraints(array $options): array
    {
        return [new Assert\AtLeastOneOf(includeInternalMessages: false, constraints: [
            new Assert\Type($this->type),
            new Assert\Sequentially([new Assert\Type('list'), new Assert\All([new Assert\Type($this->type)])]),
            new Assert\Sequentially([
                new Assert\Type('associative_array'),
                new Assert\Collection(fields: array_fill_keys($this->operators, new Assert\Optional(new Assert\Type($this->type)))),
            ]),
        ])];
    }
}
