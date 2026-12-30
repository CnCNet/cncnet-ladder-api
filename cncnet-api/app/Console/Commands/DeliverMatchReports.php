<?php

namespace App\Console\Commands;

use App\Services\MatchReports\MatchReportDelivery;
use Illuminate\Console\Command;

class DeliverMatchReports extends Command
{
    protected $signature = 'match-reports:deliver';

    protected $description = 'Post pending match reports to the Discord report forum';

    public function handle(MatchReportDelivery $delivery): int
    {
        $this->info("Delivered {$delivery->run()} match report message(s).");

        return self::SUCCESS;
    }
}
