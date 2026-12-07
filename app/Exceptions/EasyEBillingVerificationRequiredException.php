<?php

namespace App\Exceptions;

use Exception;

class EasyEBillingVerificationRequiredException extends Exception
{
    protected array $verificationInfo;

    public function __construct(string $message = 'EasyEBilling account verification required.', array $verificationInfo = [], int $code = 428)
    {
        parent::__construct($message, $code);
        $this->verificationInfo = $verificationInfo;
    }

    public function getVerificationInfo(): array
    {
        return $this->verificationInfo;
    }
}
