<?php

namespace App\Modules\Connectors;

/** The provider did not accept the stored login, or the login call failed. Nothing else was sent. */
final class LoginFailed extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $credentialsRejected = false)
    {
        parent::__construct($message);
    }
}
