<?php

namespace App\Console\Commands;

use App\Services\Analytics\AnalyticsService;
use App\Services\Identity\AuthService;
use App\Services\Identity\PhoneAuthService;
use Illuminate\Console\Command;

class PurgeOldData extends Command
{
    protected $signature = 'varagh:purge';

    protected $description = 'Delete expired sessions, spent SMS codes analytics and API log rows older than their retention periods';

    public function handle(AuthService $auth, PhoneAuthService $phone, AnalyticsService $analytics): int
    {
        $this->info('Sessions removed: '.$auth->purgeExpiredSessions());
        $this->info('SMS codes removed: '.$phone->purge());
        $analytics->purge();
        $this->info('API log rows removed: '.\App\Services\Diagnostics\ApiLog::purge());

        return self::SUCCESS;
    }
}
