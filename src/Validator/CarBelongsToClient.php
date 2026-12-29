<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/** The selected car must belong to the client named on the document. */
final class CarBelongsToClient extends Constraint
{
    public string $message = 'document.error.car_client_mismatch';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
