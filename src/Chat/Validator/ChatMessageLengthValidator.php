<?php

namespace Mibtech\FoundryBundle\Chat\Validator;

use Mibtech\FoundryBundle\Chat\ChatSettings;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class ChatMessageLengthValidator extends ConstraintValidator
{
    public function __construct(private readonly ChatSettings $settings)
    {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ChatMessageLength) {
            throw new UnexpectedTypeException($constraint, ChatMessageLength::class);
        }
        if (!\is_string($value) || mb_strlen($value) <= $this->settings->maxMessageChars) {
            return;
        }

        $this->context->buildViolation($constraint->tooLong)
            ->setParameter('limit', (string) $this->settings->maxMessageChars)
            ->addViolation();
    }
}
