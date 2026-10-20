<?php

namespace Modules\StratosCore\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Thrown by a module event listener to stop a flight from starting or being filed.
 * The message is shown to the pilot in Stratos.
 */
class FlightBlocked extends HttpException
{
    public function __construct(string $message)
    {
        parent::__construct(422, $message);
    }
}
