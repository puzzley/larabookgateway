<?php

namespace Larabookir\Gateway\Torobpay;

use Larabookir\Gateway\Exceptions\BankException;

class TorobpayException extends BankException
{
    public function __construct($message = '', $code = 0)
    {
        if ($message === '' || $message === null) {
            $message = 'خطای درگاه ترب‌پی.';
        }

        $numeric = is_numeric($code) ? (int) $code : 0;

        parent::__construct((string) $message, $numeric);
    }
}
