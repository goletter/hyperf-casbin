<?php

declare(strict_types=1);

namespace Goletter\Casbin\Exceptions;

class UnauthorizedException extends \RuntimeException
{
    /**
     * Create a new exception instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct('This action is unauthorized.', 403);
    }
}
