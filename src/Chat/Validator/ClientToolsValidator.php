<?php

namespace Mibtech\FoundryBundle\Chat\Validator;

use Mibtech\FoundryBundle\Chat\Dto\ClientToolDeclaration;
use Mibtech\FoundryBundle\Chat\Tool\Toolbox;
use Mibtech\FoundryBundle\Chat\Tool\ToolInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class ClientToolsValidator extends ConstraintValidator
{
    public function __construct(private readonly Toolbox $serverTools)
    {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ClientTools) {
            throw new UnexpectedTypeException($constraint, ClientTools::class);
        }
        if (!\is_array($value) || [] === $value) {
            return;
        }

        if (\count($value) > ClientTools::MAX_COUNT) {
            $this->context->buildViolation($constraint->tooMany)->setParameter('limit', (string) ClientTools::MAX_COUNT)->addViolation();
        }
        if (\strlen((string) json_encode($value)) > ClientTools::MAX_TOTAL_BYTES) {
            $this->context->buildViolation($constraint->tooLarge)->setParameter('limit', (string) ClientTools::MAX_TOTAL_BYTES)->addViolation();
        }

        $serverTools = array_map(static fn (ToolInterface $tool): string => $tool->name(), $this->serverTools->tools());
        $seen = [];
        foreach ($value as $i => $tool) {
            if (!$tool instanceof ClientToolDeclaration || null === $tool->name) {
                continue;
            }
            if (isset($seen[$tool->name])) {
                $this->context->buildViolation($constraint->repeated)->setParameter('name', $tool->name)->atPath(\sprintf('[%d].name', $i))->addViolation();
            }
            if (\in_array($tool->name, $serverTools, true)) {
                $this->context->buildViolation($constraint->taken)->setParameter('name', $tool->name)->atPath(\sprintf('[%d].name', $i))->addViolation();
            }
            $seen[$tool->name] = true;
        }
    }
}
