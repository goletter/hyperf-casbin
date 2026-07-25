<?php

declare(strict_types=1);

namespace Goletter\Casbin\Event;

class PipeMessage
{
    public const LOAD_POLICY = 'loadPolicy';

    public function __construct(
        public string $action,
        public array $data = []
    ) {
    }
}
