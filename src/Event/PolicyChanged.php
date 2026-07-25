<?php

declare(strict_types=1);

namespace Goletter\Casbin\Event;

class PolicyChanged
{
    public array $data = [];

    public function __construct(mixed ...$data)
    {
        $this->data = $data;
    }
}
