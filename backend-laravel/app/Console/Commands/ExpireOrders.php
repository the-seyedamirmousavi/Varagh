<?php

namespace App\Console\Commands;

use App\Services\Commerce\OrderService;
use Illuminate\Console\Command;

class ExpireOrders extends Command
{
    protected $signature = 'varagh:expire-orders';

    protected $description = 'Expire unpaid orders past their deadline';

    public function handle(OrderService $orders): int
    {
        $this->info('Expired '.$orders->expireStale().' orders');

        return self::SUCCESS;
    }
}
