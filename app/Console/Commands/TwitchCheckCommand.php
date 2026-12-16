<?php

namespace App\Console\Commands;

use App\Services\Twitch\TwitchHealthCheck;
use Illuminate\Console\Command;

class TwitchCheckCommand extends Command
{
    protected $signature = 'twitch:check';

    protected $description = 'Check the connection to Twitch end to end';

    public function handle(TwitchHealthCheck $health): int
    {
        $failed = false;

        foreach ($health->run() as $check) {
            $this->line(($check['ok'] ? '[OK]' : '[FAIL]')." {$check['check']} — {$check['detail']}");
            $failed = $failed || ! $check['ok'];
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
