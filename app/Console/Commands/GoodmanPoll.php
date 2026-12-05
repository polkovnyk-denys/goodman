<?php

namespace App\Console\Commands;

use App\Services\Goodman\GoodmanApplication;
use App\Services\Goodman\GoodmanConfig;
use App\Services\Goodman\Telegram\TelegramError;
use Illuminate\Console\Command;

final class GoodmanPoll extends Command
{
    protected $signature = 'goodman:poll {--once : Receive one batch of updates}';

    protected $description = 'Receive updates for the main Goodman bot through Telegram long polling';

    public function handle(GoodmanApplication $application): int
    {
        $telegram = $application->telegram();
        $offset = 0;
        do {
            try {
                $updates = $telegram('getUpdates', [
                    'offset' => $offset, 'timeout' => 25, 'allowed_updates' => GoodmanConfig::UPDATES,
                ], 33);
                foreach ($updates as $update) {
                    if (! $application->update($update)) {
                        break;
                    }
                    $offset = $update['update_id'] + 1;
                }
                if (! $updates) {
                    $offset = 0;
                }
            } catch (TelegramError $exception) {
                $this->error($exception->getMessage());
                if ($this->option('once') || in_array($exception->getCode(), [401, 409], true)) {
                    return self::FAILURE;
                }
                sleep(3);
            }
        } while (! $this->option('once'));

        return self::SUCCESS;
    }
}
