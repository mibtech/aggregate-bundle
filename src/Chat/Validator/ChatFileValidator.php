<?php

namespace Mibtech\FoundryBundle\Chat\Validator;

use Mibtech\FoundryBundle\Chat\ChatFiles;
use Mibtech\FoundryBundle\Chat\ChatSettings;
use Mibtech\FoundryBundle\Chat\Dto\ChatFileInput;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class ChatFileValidator extends ConstraintValidator
{
    public function __construct(private readonly ChatSettings $settings)
    {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ChatFile) {
            throw new UnexpectedTypeException($constraint, ChatFile::class);
        }
        if (!$value instanceof ChatFileInput) {
            return;
        }

        $content = ChatFiles::decodeDataUrl($value->url);
        if (null === $content || '' === $content) {
            $this->context->buildViolation($constraint->unreadable)->atPath('url')->addViolation();

            return;
        }
        if (\strlen($content) > ChatFiles::MAX_BYTES) {
            $this->context->buildViolation($constraint->tooLarge)
                ->atPath('url')
                ->setParameter('limit', (string) intdiv(ChatFiles::MAX_BYTES, 1024 * 1024))
                ->addViolation();

            return;
        }
        if (!ChatFiles::accepts(ChatFiles::typeOf($content, (string) $value->filename), $this->settings->codeExecution)) {
            $this->context->buildViolation($this->settings->codeExecution ? $constraint->type : $constraint->typeWithoutCodeExecution)->atPath('url')->addViolation();
        }
    }
}
