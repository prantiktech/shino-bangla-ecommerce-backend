<?php

namespace App\Enums;

/**
 * How far a newsletter has got.
 *
 * Sending is queued in chunks, so a campaign is Sending for as long as the
 * queue is working through it - which is also what stops it being sent twice.
 */
enum CampaignStatus: string
{
    case Draft = 'draft';
    case Scheduled = 'scheduled';
    case Sending = 'sending';
    case Sent = 'sent';

    public function isEditable(): bool
    {
        return in_array($this, [self::Draft, self::Scheduled], true);
    }
}
