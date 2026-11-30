<?php

namespace App\Orchestration;

use App\Models\EmailOutbox;
use App\Models\Notification;
use App\Models\NotificationDigestItem;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * In-app notifications and the emails that go with them (NestJS
 * NotificationService). Messages are plain text: the dashboard shows them as
 * text, and they are escaped before they become email HTML.
 */
class Notifications
{
    public const SUCCESS = 'success';
    public const FAIL = 'fail';
    public const INFO = 'info';

    /**
     * Records the notification and, with sendEmail, either queues it for the
     * organization's digest or emails the members whose preferences allow it.
     */
    public static function inApp(string $organizationId, string $subject, string $message, bool $sendEmail = false, bool $digest = false, string $type = self::SUCCESS): Notification
    {
        return DB::transaction(function () use ($organizationId, $subject, $message, $sendEmail, $digest, $type): Notification {
            $notification = Notification::query()->create(['organization_id' => $organizationId, 'content' => $message]);
            if (! $sendEmail) {
                return $notification;
            }
            if ($digest) {
                NotificationDigestItem::query()->create([
                    'organization_id' => $organizationId, 'title' => $subject, 'message' => $message, 'type' => $type,
                ]);
            } else {
                self::emailOrganization($organizationId, $subject, e($message), $type);
            }

            return $notification;
        });
    }

    /** Emails the organization's members, honouring their preferences for the type. */
    public static function emailOrganization(string $organizationId, string $subject, string $html, ?string $type = null): void
    {
        foreach (self::members($organizationId) as $user) {
            // 'info' (and an untyped email) is always sent.
            if (in_array($type, [self::SUCCESS, self::FAIL], true) && ! self::allows($user, $type)) {
                continue;
            }
            Mailer::send($user->email, $subject, $html, EmailOutbox::TOP);
        }
    }

    /** Whether the user receives emails of this type (NestJS digest filter). */
    public static function allows(User $user, string $type): bool
    {
        return match ($type) {
            self::SUCCESS => $user->send_success_emails,
            self::FAIL => $user->send_failure_emails,
            default => true,
        };
    }

    /** @return Collection<int, User> the organization's active members */
    public static function members(string $organizationId): Collection
    {
        return OrganizationMembership::query()->where('organization_id', $organizationId)->where('disabled', false)
            ->whereHas('user')->with('user')->orderBy('created_at')->orderBy('id')->get()
            ->map(static fn (OrganizationMembership $membership) => $membership->user);
    }
}
