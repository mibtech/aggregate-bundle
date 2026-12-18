<?php

namespace Mibtech\FoundryBundle\Chat\Validator;

use Mibtech\FoundryBundle\Chat\ChatFiles;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Counts the files before any is decoded: a request with too many is refused without reading them.
 */
final class ChatFileListValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ChatFileList) {
            throw new UnexpectedTypeException($constraint, ChatFileList::class);
        }
        if (!\is_array($value)) {
            return;
        }
        if (\count($value) > ChatFiles::MAX_FILES) {
            $this->context->buildViolation($constraint->tooMany)
                ->setParameter('limit', (string) ChatFiles::MAX_FILES)
                ->addViolation();

            return;
        }

        $validator = $this->context->getValidator()->inContext($this->context);
        foreach ($value as $i => $file) {
            $validator->atPath('['.$i.']')->validate($file);
        }
    }
}
