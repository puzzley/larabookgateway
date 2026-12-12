<?php

namespace Larabookir\Gateway\Snapppay;

use Larabookir\Gateway\Exceptions\BankException;

class SnapppayException extends BankException
{
    public function __construct($message = '', $code = 0)
    {
        if ($message === '' || $message === null) {
            $message = 'خطای درگاه اسنپ‌پی.';
        }

        $numeric = is_numeric($code) ? (int) $code : 0;

        parent::__construct((string) $message, $numeric);
    }
}
