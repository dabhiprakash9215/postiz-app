<?php

namespace App\Orchestration;

use App\Models\EmailOutbox;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Email outbox (NestJS EmailService). send() only records the email, joining
 * the caller's transaction; the orchestrator delivers it with a rate limit.
 * The html argument is trusted markup: callers escape any user or provider
 * controlled text before passing it.
 */
class Mailer
{
    public static function send(string $to, string $subject, string $html, string $priority = EmailOutbox::TOP, ?string $replyTo = null): ?EmailOutbox
    {
        if ($to === '' || $subject === '') {
            return null;
        }

        return EmailOutbox::query()->create([
            'to' => Str::limit($to, 254, ''), 'subject' => Str::limit($subject, 255), 'html' => $html,
            'reply_to' => $replyTo, 'priority' => $priority === EmailOutbox::BOTTOM ? EmailOutbox::BOTTOM : EmailOutbox::TOP,
            'status' => EmailOutbox::QUEUED, 'attempts' => 0, 'available_at' => now(),
        ]);
    }

    /** Delivers one outbox row now with the configured mailer. Throws when the mailer fails. */
    public static function deliver(EmailOutbox $email): void
    {
        $settings = rtrim((string) config('postiz.frontend_url'), '/').'/settings';
        Mail::html(self::wrap($email->subject, $email->html, $settings), function ($message) use ($email, $settings): void {
            $message->to($email->to)->subject($email->subject);
            if ($email->reply_to) {
                $message->replyTo($email->reply_to);
            }
            // Mail clients show an unsubscribe link that opens the notification settings.
            if (config('postiz.frontend_url')) {
                $message->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$settings.'>');
            }
        });
    }

    /** The NestJS email layout around the message body. */
    public static function wrap(string $subject, string $html, string $settingsUrl): string
    {
        $subject = e($subject);
        $sender = e((string) config('mail.from.name'));
        $settingsUrl = e($settingsUrl);

        return <<<HTML
<div style="background: linear-gradient(to bottom right, #e6f2ff, #f0e6ff); display: flex; align-items: center; justify-content: center; padding: 2rem;">
    <div style="background-color: rgba(255, 255, 255, 0.9); border-radius: 0.5rem; box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04); max-width: 48rem; width: 100%; padding: 2rem;">
        <h1 style="font-size: 1.875rem; font-weight: bold; margin-bottom: 1.5rem; text-align: left; color: #1f2937;">{$subject}</h1>
        <div style="margin-bottom: 2rem; color: #374151;">
            {$html}
        </div>
        <div style="display: flex; align-items: center; border-top: 1px solid #e5e7eb; padding-top: 1.5rem;">
            <div>
                <h2 style="font-size: 1.25rem; font-weight: 600; color: #1f2937; margin: 0;">{$sender}</h2>
                <div style="font-size: 12px">
                    You can change your notification preferences in your <a href="{$settingsUrl}">account settings.</a>
                </div>
            </div>
        </div>
    </div>
</div>
HTML;
    }
}
