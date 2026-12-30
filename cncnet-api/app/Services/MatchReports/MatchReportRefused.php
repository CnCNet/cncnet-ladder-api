<?php

namespace App\Services\MatchReports;

use Exception;

/**
 * A submission the rules do not allow. The message is shown to the user.
 */
class MatchReportRefused extends Exception
{
    public function __construct(string $message, public readonly int $status)
    {
        parent::__construct($message);
    }
}
