<?php

namespace App\Services\Media;

use App\Models\Credit;

/**
 * Metered AI work, ported from SubscriptionService.checkCredits/useCredit/
 * chargeCredits/refundCredits. The Laravel API has no subscriptions, so the
 * monthly allowance per organization comes from config (calendar month, UTC)
 * and an empty allowance means unmetered, the way an install without billing
 * treats it. Usage is a ledger of rows; the caller picks the id of a charge so
 * charging the same work twice is one row and the same id refunds it.
 */
class Credits
{
    public const AI_IMAGES = 'ai_images';
    public const AI_VIDEOS = 'ai_videos';
    public const CLIPPING_MINUTES = 'clipping_minutes';

    public function metered(string $type): bool
    {
        return $this->allowance($type) !== null;
    }

    /** What is left this month, or null when the type is not metered. */
    public function balance(string $organizationId, string $type): ?int
    {
        $allowance = $this->allowance($type);
        if ($allowance === null) {
            return null;
        }

        return $allowance - (int) Credit::query()->where('organization_id', $organizationId)->where('type', $type)
            ->where('created_at', '>=', now()->utc()->startOfMonth())->sum('credits');
    }

    public function charge(string $id, string $organizationId, string $type, int $credits): void
    {
        $time = now()->format('Y-m-d H:i:s.v');
        Credit::query()->insertOrIgnore([
            'id' => $id, 'organization_id' => $organizationId, 'type' => $type, 'credits' => $credits,
            'created_at' => $time, 'updated_at' => $time,
        ]);
    }

    public function refund(string $organizationId, string $id): void
    {
        Credit::query()->whereKey($id)->where('organization_id', $organizationId)->delete();
    }

    private function allowance(string $type): ?int
    {
        $value = config(match ($type) {
            self::AI_IMAGES => 'postiz.ai_image_credits',
            self::AI_VIDEOS => 'postiz.ai_video_credits',
            self::CLIPPING_MINUTES => 'postiz.clipping_minutes',
        });

        return $value === null || $value === '' ? null : (int) $value;
    }
}
