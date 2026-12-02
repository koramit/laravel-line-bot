<?php

namespace Koramit\LaravelLINEBot\Console;

use Illuminate\Console\Command;
use Koramit\LaravelLINEBot\HandleWebhook;
use Koramit\LaravelLINEBot\Models\LINEWebhookEvent;
use Throwable;

class RetryWebhooks extends Command
{
    protected $signature = 'line:retry-webhooks {--limit=100 : Maximum number of events to attempt}';

    protected $description = 'Process pending, failed, and interrupted LINE webhook events without a queue worker';

    public function handle(HandleWebhook $handler): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($limit === false) {
            $this->error('The --limit option must be a positive integer.');

            return self::INVALID;
        }

        $ids = LINEWebhookEvent::query()->retryable()->orderBy('id')->limit($limit)->pluck('id');
        $completed = 0;
        $failed = 0;
        foreach ($ids as $id) {
            try {
                if ($handler->process($id)) {
                    $completed++;
                }
            } catch (Throwable $exception) {
                $failed++;
                report($exception);
                $this->error("Webhook record {$id} failed: {$exception->getMessage()}");
            }
        }

        $this->info("Completed: {$completed}; failed: {$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
