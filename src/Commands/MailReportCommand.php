<?php

namespace Wardtech\Connector\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Wardtech\Connector\Mail\MailReporter;

class MailReportCommand extends Command
{
    protected $signature = 'wardtech:mail-report
        {--dry-run : Display the payload without sending it}';

    protected $description = 'Send queued mail failures, or the mail-health heartbeat, to the Wardtech dashboard';

    public function handle(MailReporter $reporter): int
    {
        if ($this->option('dry-run')) {
            $pending = Cache::get(MailReporter::PENDING_KEY, []);
            $payload = $reporter->payload(
                $pending === [] ? 'mail_summary' : 'mail_failure',
                $pending,
                (int) Cache::get(MailReporter::DROPPED_KEY, 0)
            );

            $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        if (! $reporter->canSend()) {
            $this->warn('Mail reporting is disabled or WARDTECH_TOKEN is not set. Nothing sent.');

            return self::SUCCESS;
        }

        try {
            $result = $reporter->deliver();
        } catch (\Throwable $e) {
            $this->error('Mail report failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info($result['event'] === 'mail_failure'
            ? "Reported {$result['sent']} mail failure(s) to ".config('wardtech.url')
            : 'Mail health heartbeat sent to '.config('wardtech.url'));

        return self::SUCCESS;
    }
}
