<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\CampaignStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreCampaignRequest;
use App\Http\Requests\Api\V1\Admin\UpdateCampaignRequest;
use App\Http\Resources\Api\V1\Admin\NewsletterCampaignResource;
use App\Http\Resources\Api\V1\Admin\NewsletterSubscriberResource;
use App\Jobs\SendNewsletterCampaign;
use App\Models\NewsletterCampaign;
use App\Models\NewsletterSubscriber;
use App\Services\Content\HtmlSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The mailing list and what goes out on it. Requires `marketing.view` to read
 * and `marketing.update` to write or send.
 */
class NewsletterController extends Controller
{
    public function __construct(protected HtmlSanitizer $sanitizer) {}

    /**
     * Everyone on the list. `subscribed=0` shows those who have left.
     */
    public function subscribers(Request $request): AnonymousResourceCollection
    {
        $query = NewsletterSubscriber::query();

        $request->has('subscribed') && ! $request->boolean('subscribed')
            ? $query->whereNotNull('unsubscribed_at')
            : $query->subscribed();

        if ($request->filled('q')) {
            $query->where('email', 'like', '%'.addcslashes($request->string('q')->toString(), '%_\\').'%');
        }

        $subscribers = $query->orderByDesc('id')->paginate($this->perPage($request));

        return NewsletterSubscriberResource::collection($subscribers)->additional(['meta' => [
            'subscribed' => NewsletterSubscriber::query()->subscribed()->count(),
        ]]);
    }

    public function campaigns(Request $request): AnonymousResourceCollection
    {
        $campaigns = NewsletterCampaign::query()
            ->with('author:id,name')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return NewsletterCampaignResource::collection($campaigns);
    }

    public function show(NewsletterCampaign $campaign): NewsletterCampaignResource
    {
        return new NewsletterCampaignResource($campaign->load('author:id,name'));
    }

    public function store(StoreCampaignRequest $request): JsonResponse
    {
        $campaign = new NewsletterCampaign;
        $campaign->forceFill([
            'subject' => $request->string('subject')->toString(),
            'body' => (string) $this->sanitizer->clean($request->string('body')->toString()),
            'scheduled_at' => $request->filled('scheduled_at') ? $request->date('scheduled_at') : null,
            'status' => $request->filled('scheduled_at') ? CampaignStatus::Scheduled : CampaignStatus::Draft,
            'user_id' => $this->authenticatedUser($request)->id,
        ])->save();

        return NewsletterCampaignResource::make($campaign)->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Edit a campaign that has not gone out. One that has is a record of what
     * people were sent, and changing it would make that record a lie.
     */
    public function update(UpdateCampaignRequest $request, NewsletterCampaign $campaign): NewsletterCampaignResource
    {
        $this->assertEditable($campaign);

        $changes = [];

        if ($request->filled('subject')) {
            $changes['subject'] = $request->string('subject')->toString();
        }

        if ($request->filled('body')) {
            $changes['body'] = (string) $this->sanitizer->clean($request->string('body')->toString());
        }

        if ($request->has('scheduled_at')) {
            $changes['scheduled_at'] = $request->filled('scheduled_at') ? $request->date('scheduled_at') : null;
            $changes['status'] = $changes['scheduled_at'] === null ? CampaignStatus::Draft : CampaignStatus::Scheduled;
        }

        $campaign->forceFill($changes)->save();

        return new NewsletterCampaignResource($campaign->refresh()->load('author:id,name'));
    }

    /**
     * Send it now. The work is queued, so this answers at once; watch
     * `sent_count` to see how far it has got.
     */
    public function send(NewsletterCampaign $campaign): NewsletterCampaignResource
    {
        $this->assertEditable($campaign);

        // Marked before the job is dispatched, so a second click finds it
        // already sending rather than queueing the whole list twice.
        $campaign->forceFill(['status' => CampaignStatus::Sending])->save();

        SendNewsletterCampaign::dispatch($campaign);

        return new NewsletterCampaignResource($campaign->refresh()->load('author:id,name'));
    }

    public function destroy(NewsletterCampaign $campaign): JsonResponse
    {
        $this->assertEditable($campaign);

        $campaign->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    protected function assertEditable(NewsletterCampaign $campaign): void
    {
        if (! $campaign->status->isEditable()) {
            throw new ConflictHttpException('This campaign has already been sent.');
        }
    }
}
