<?php

namespace App\Console\Commands;

use App\Services\UpsetAlerts\UpsetAlertDelivery;
use Illuminate\Console\Command;

class DeliverUpsetAlerts extends Command
{
    protected $signature = 'upset-alerts:deliver';

    protected $description = 'Post ra2-2v2 upsets to Discord and delete overturned ones';

    public function handle(UpsetAlertDelivery $delivery): int
    {
        $result = $delivery->run();
        $this->info("Posted {$result['posted']} and deleted {$result['deleted']} upset alert(s).");

        return self::SUCCESS;
    }
}
