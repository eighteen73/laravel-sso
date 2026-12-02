<?php

namespace Eighteen73\SSO\Exceptions;

use RuntimeException;

/**
 * Not an SSOException: its message is technical detail for the log, never for users.
 */
class InvalidTokenException extends RuntimeException
{
    //
}
