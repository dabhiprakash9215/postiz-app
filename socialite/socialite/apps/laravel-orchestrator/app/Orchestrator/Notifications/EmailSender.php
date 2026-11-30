<?php

namespace App\Orchestrator\Notifications;

use App\Models\EmailOutbox;
use App\Orchestration\Mailer;
use App\Orchestration\Redact;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Delivers the email outbox (the NestJS email task queues). One sender runs at
 * a time, so the per-second rate holds across workers; 'top' and 'bottom'
 * share it 3:2.
 * Each row is claimed with a compare-and-set lease, so it is never sent twice
 * concurrently. A sender that dies after the mailer accepted an email but
 * before marking it sent leaves the row to be sent again after the lease.
 */
class EmailSender
{
    private const LEASE_SECONDS = 120;

    private const BACKOFF = [60, 300, 900, 3600];

    /** @return array{sent: int, retried: int, failed: int}|null null when another sender holds the lock */
    public function run(int $limit, int $seconds): ?array
    {
        $lock = Cache::lock('postiz-orchestrator-mail', max(60, $seconds + 30));
        if (! $lock->get()) {
            return null;
        }

        $counts = ['sent' => 0, 'retried' => 0, 'failed' => 0];
        try {
            $interval = (int) (1_000_000_000 / max(1, (int) config('notifications.mail_per_second')));
            $deadline = hrtime(true) + $seconds * 1_000_000_000;
            $nextSend = hrtime(true);
            $done = 0;
            while ($done < $limit && hrtime(true) < $deadline) {
                $ids = $this->batch(min(20, $limit - $done));
                if ($ids === []) {
                    break;
                }
                foreach ($ids as $id) {
                    if ($done >= $limit || hrtime(true) >= $deadline) {
                        break;
                    }
                    $wait = $nextSend - hrtime(true);
                    if ($wait > 0) {
                        usleep(intdiv($wait, 1000));
                    }
                    $outcome = $this->sendOne($id);
                    if ($outcome !== null) {
                        $counts[$outcome]++;
                        $done++;
                        $nextSend = hrtime(true) + $interval;
                    }
                }
            }
        } finally {
            $lock->release();
        }

        return $counts;
    }

    /**
     * The next due emails, 'top' and 'bottom' interleaved 3:2 like the NestJS
     * priority (3/s) and bulk (2/s) queues, so a stream of notifications
     * cannot starve digests and streak emails.
     *
     * @return list<string>
     */
    private function batch(int $size): array
    {
        $next = fn (bool $top) => EmailOutbox::query()->due()->where('priority', $top ? '=' : '!=', EmailOutbox::TOP)
            ->orderBy('available_at')->orderBy('id')->limit($size)->pluck('id')->all();
        [$top, $bottom] = [$next(true), $next(false)];
        $ids = [];
        while (count($ids) < $size && ($top !== [] || $bottom !== [])) {
            array_push($ids, ...array_splice($top, 0, 3), ...array_splice($bottom, 0, 2));
        }

        return array_slice($ids, 0, $size);
    }

    /** Sends one row if it can be claimed. */
    public function sendOne(string $id): ?string
    {
        $lease = (string) Str::uuid();
        $claimed = EmailOutbox::query()->whereKey($id)->due()->update([
            'status' => EmailOutbox::SENDING, 'lease_id' => $lease,
            'leased_until' => now()->addSeconds(self::LEASE_SECONDS), 'attempts' => DB::raw('attempts + 1'),
        ]);
        if ($claimed !== 1) {
            return null;
        }
        $email = EmailOutbox::query()->findOrFail($id);
        $owned = EmailOutbox::query()->whereKey($id)->where('status', EmailOutbox::SENDING)->where('lease_id', $lease);
        $released = ['lease_id' => null, 'leased_until' => null];
        $maxAttempts = max(1, (int) config('notifications.mail_max_attempts'));

        if (! str_contains($email->to, '@')) {
            $owned->update($released + ['status' => EmailOutbox::FAILED, 'last_error' => 'The recipient is not an email address.']);

            return 'failed';
        }
        if ($email->attempts > $maxAttempts) {
            $owned->update($released + ['status' => EmailOutbox::FAILED, 'last_error' => $email->last_error ?: 'A sender stopped during the last attempt.']);

            return 'failed';
        }

        try {
            Mailer::deliver($email);
        } catch (Throwable $exception) {
            $error = Redact::message($exception->getMessage()) ?: $exception::class;
            Log::warning('Email delivery failed', ['email_id' => $id, 'attempt' => $email->attempts, 'error' => $error]);
            if ($email->attempts >= $maxAttempts) {
                $owned->update($released + ['status' => EmailOutbox::FAILED, 'last_error' => $error]);

                return 'failed';
            }
            $owned->update($released + [
                'status' => EmailOutbox::QUEUED, 'last_error' => $error,
                'available_at' => now()->addSeconds(self::BACKOFF[$email->attempts - 1] ?? 3600),
            ]);

            return 'retried';
        }

        $owned->update($released + ['status' => EmailOutbox::SENT, 'sent_at' => now(), 'last_error' => null]);
        Log::info('Email sent', ['email_id' => $id, 'attempt' => $email->attempts]);

        return 'sent';
    }
}
