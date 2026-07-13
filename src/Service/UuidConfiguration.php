<?php

declare(strict_types=1);

namespace JACQ\Service;

readonly class UuidConfiguration
{
    public function __construct(public protected(set) string $endpoint, public protected(set) string $secret, public protected(set) string $prefix)
    {
    }


}
