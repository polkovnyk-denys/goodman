<?php

namespace App\Console\Commands;

use App\Services\Goodman\GoodmanApplication;
use App\Services\Goodman\Notifications\ServiceNotifications;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

final class GoodmanTick extends Command
{
    protected $signature = 'goodman:tick';

    protected $description = 'Deliver pending Goodman automations, announcements, support replies and service notifications';

    public function handle(GoodmanApplication $application, ServiceNotifications $service): int
    {
        $lock = Cache::lock('goodman:tick', 3600);
        if (! $lock->get()) {
            return self::SUCCESS;
        }

        try {
            try {
                if ((string) config('goodman.bot_token') !== '') {
                    $application->tick();
                }
            } finally {
                $service->deliverDue();
            }

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
