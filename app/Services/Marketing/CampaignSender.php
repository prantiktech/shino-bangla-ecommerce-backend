<?php

namespace App\Services\Marketing;

use App\Enums\CampaignStatus;
use App\Models\NewsletterCampaign;
use App\Models\NewsletterSubscriber;
use App\Notifications\NewsletterMessage;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Notification;

/**
 * Works through the mailing list for one campaign.
 *
 * Addresses are taken in chunks and the count of what has gone out is written
 * as it goes, so a campaign that dies half way can be seen to have died half
 * way. Anyone who has unsubscribed is skipped at the moment of sending, not
 * when the campaign was written - somebody who left this morning does not get
 * this afternoon's email.
 */
class CampaignSender
{
    protected const int CHUNK = 200;

    public function send(NewsletterCampaign $campaign): void
    {
        if ($campaign->status === CampaignStatus::Sent) {
            return;
        }

        $campaign->forceFill([
            'status' => CampaignStatus::Sending,
            'recipient_count' => NewsletterSubscriber::query()->subscribed()->count(),
            'sent_count' => 0,
        ])->save();

        $sent = 0;

        NewsletterSubscriber::query()
            ->subscribed()
            ->chunkById(self::CHUNK, function (Collection $subscribers) use ($campaign, &$sent): void {
                foreach ($subscribers as $subscriber) {
                    /** @var NewsletterSubscriber $subscriber */
                    Notification::route('mail', $subscriber->email)
                        ->notify(new NewsletterMessage($campaign, $subscriber->token));

                    $sent++;
                }

                $campaign->forceFill(['sent_count' => $sent])->save();
            });

        $campaign->forceFill([
            'status' => CampaignStatus::Sent,
            'sent_count' => $sent,
            'sent_at' => now(),
        ])->save();
    }
}
