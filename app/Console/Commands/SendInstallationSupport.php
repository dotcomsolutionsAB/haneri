<?php

namespace App\Console\Commands;

use App\services\InstallationSupportService;
use Illuminate\Console\Command;

class SendInstallationSupport extends Command
{
    protected $signature = 'shipments:send-installation';

    protected $description = 'Send the Installation & Support follow-up 5 hours after a shipment is delivered';

    public function handle(InstallationSupportService $installation): int
    {
        $count = $installation->sendDue();
        $this->info('Sent '.$count.' installation support message(s).');

        return self::SUCCESS;
    }
}
