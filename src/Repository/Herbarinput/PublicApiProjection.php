<?php

declare(strict_types=1);

namespace JACQ\Repository\Herbarinput;

/**
 * Shared helpers for the read only projections used by the public JACQ API.
 */
trait PublicApiProjection
{
    /**
     * Optional values of the legacy tables are stored as null as well as empty
     * strings; both are published as null and nothing is inferred.
     */
    protected static function optionalText(mixed $value): ?string
    {
        if (null === $value) {
            return null;
        }

        $value = (string) $value;

        return '' === trim($value) ? null : $value;
    }
}
