<?php

namespace App\Jobs;

use App\Models\NewsletterCampaign;
use App\Services\Marketing\CampaignSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends one newsletter to the whole list, in the background.
 *
 * A campaign to ten thousand addresses cannot happen inside a request, and
 * must not start again from the beginning if it stumbles half way - so the
 * sender works in chunks and records how far it has got.
 */
class SendNewsletterCampaign implements ShouldQueue
{
    use Queueable;

    public int $timeout = 3600;

    public int $tries = 1;

    public function __construct(public readonly NewsletterCampaign $campaign) {}

    public function handle(CampaignSender $sender): void
    {
        $sender->send($this->campaign);
    }
}
