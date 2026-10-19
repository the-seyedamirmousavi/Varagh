<?php

namespace App\Console\Commands;

use App\Services\Commerce\Payment\PaymentService;
use Illuminate\Console\Command;

class ReconcilePayments extends Command
{
    protected $signature = 'varagh:reconcile-payments';

    protected $description = 'Re-verify open payment attempts with the gateway (lost callbacks)';

    public function handle(PaymentService $payments): int
    {
        $this->info('Examined '.$payments->reconcileOnce().' open payment attempts');

        return self::SUCCESS;
    }
}
