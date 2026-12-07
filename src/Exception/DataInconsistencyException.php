<?php

declare(strict_types=1);

namespace JACQ\Exception;

/**
 * The database contains records which cannot be published as documented, for
 * example provinces referring to a country which does not exist.
 *
 * Such records must never be omitted silently, instead the request fails.
 */
class DataInconsistencyException extends ApplicationException
{
}
