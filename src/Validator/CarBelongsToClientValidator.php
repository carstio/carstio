<?php

declare(strict_types=1);

namespace App\Validator;

use App\Entity\Sales\Offer;
use App\Entity\Workshop\WorkOrder;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

final class CarBelongsToClientValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof CarBelongsToClient) {
            throw new UnexpectedTypeException($constraint, CarBelongsToClient::class);
        }

        if ($value === null) {
            return;
        }

        if (!$value instanceof WorkOrder && !$value instanceof Offer) {
            throw new UnexpectedValueException($value, WorkOrder::class . '|' . Offer::class);
        }

        $client = $value->getClient();
        $owner = $value->getCar()?->getClient();
        if ($client === null || $owner === null) {
            return;
        }

        if ($client === $owner || ($client->getId() !== null && $client->getId() === $owner->getId())) {
            return;
        }

        $this->context->buildViolation($constraint->message)
            ->atPath('car')
            ->addViolation();
    }
}
