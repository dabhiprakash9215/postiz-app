<?php

namespace App\Orchestrator\Notifications;

use App\Models\EmailOutbox;
use App\Models\NotificationDigestItem;
use App\Orchestration\Mailer;
use App\Orchestration\Notifications;
use Illuminate\Support\Facades\DB;

/**
 * digestEmailWorkflow: an hour after an organization's first pending digest
 * item, every member gets one email with the items their preferences allow,
 * and exactly the batch that was sent is cleared.
 */
class Digest
{
    /** @return int organizations whose digest was sent */
    public function run(): int
    {
        $organizations = NotificationDigestItem::query()->groupBy('organization_id')
            ->havingRaw('min(created_at) <= ?', [now()->subHour()->format('Y-m-d H:i:s.v')])->pluck('organization_id');

        $sent = 0;
        foreach ($organizations as $organizationId) {
            $sent += $this->send($organizationId) ? 1 : 0;
        }

        return $sent;
    }

    public function send(string $organizationId): bool
    {
        return DB::transaction(function () use ($organizationId): bool {
            // The lock makes a concurrent run wait and then find the batch gone.
            $batch = NotificationDigestItem::query()->where('organization_id', $organizationId)->where('created_at', '<=', now())
                ->orderBy('created_at')->orderBy('id')->lockForUpdate()->get();
            if ($batch->isEmpty()) {
                return false;
            }

            foreach (Notifications::members($organizationId) as $user) {
                $items = $batch->filter(fn (NotificationDigestItem $item) => Notifications::allows($user, $item->type))->values();
                if ($items->isEmpty()) {
                    continue;
                }
                Mailer::send(
                    $user->email,
                    $items->count() === 1 ? (string) $items[0]->title : '[Postiz] Your latest notifications',
                    $items->map(fn (NotificationDigestItem $item) => e($item->message))->implode('<br/>'),
                    EmailOutbox::BOTTOM,
                );
            }
            NotificationDigestItem::query()->whereKey($batch->modelKeys())->delete();

            return true;
        }, attempts: 3);
    }
}
