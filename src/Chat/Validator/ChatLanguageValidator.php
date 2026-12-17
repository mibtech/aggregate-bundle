<?php

namespace Mibtech\FoundryBundle\Chat\Validator;

use Mibtech\FoundryBundle\Chat\ChatSettings;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class ChatLanguageValidator extends ConstraintValidator
{
    public function __construct(private readonly ChatSettings $settings)
    {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ChatLanguage) {
            throw new UnexpectedTypeException($constraint, ChatLanguage::class);
        }
        if (null === $value || '' === $value || \array_key_exists((string) $value, $this->settings->languages)) {
            return;
        }

        $this->context->buildViolation($constraint->unknown)
            ->setParameter('locales', implode(', ', array_keys($this->settings->languages)))
            ->addViolation();
    }
}
