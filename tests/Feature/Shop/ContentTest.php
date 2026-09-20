<?php

namespace Tests\Feature\Shop;

use App\Enums\CampaignStatus;
use App\Enums\PermissionName;
use App\Models\ContactMessage;
use App\Models\NewsletterCampaign;
use App\Models\NewsletterSubscriber;
use App\Models\Page;
use App\Models\User;
use App\Notifications\NewsletterMessage;
use Illuminate\Support\Facades\Notification;
use Tests\ApiTestCase;

/**
 * Pages, questions, the contact form and the mailing list.
 */
class ContentTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    protected function editor(): string
    {
        return $this->tokenFor(User::factory()->withPermissions(
            PermissionName::ContentView,
            PermissionName::ContentCreate,
            PermissionName::ContentUpdate,
            PermissionName::ContentDelete,
        )->create());
    }

    protected function marketer(): string
    {
        return $this->tokenFor(User::factory()->withPermissions(
            PermissionName::MarketingView,
            PermissionName::MarketingUpdate,
        )->create());
    }

    public function test_a_page_is_written_in_the_back_office_and_read_on_the_shop(): void
    {
        $token = $this->editor();

        $id = $this->withToken($token)
            ->postJson(route('api.v1.admin.pages.store'), [
                'title' => 'Delivery & returns',
                'content' => '<p>We deliver across Bangladesh.</p>',
            ])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'delivery-returns')
            ->json('data.id');

        $this->getJson(route('api.v1.catalog.pages.show', 'delivery-returns'))
            ->assertOk()
            ->assertJsonPath('data.title', 'Delivery & returns')
            ->assertJsonPath('data.content', '<p>We deliver across Bangladesh.</p>');

        $this->withToken($token)
            ->putJson(route('api.v1.admin.pages.update', $id), ['is_active' => false])
            ->assertOk();

        // Unpublished pages are gone from the shop at once.
        $this->getJson(route('api.v1.catalog.pages.show', 'delivery-returns'))->assertNotFound();
    }

    public function test_page_content_is_sanitised_before_it_is_stored(): void
    {
        $this->withToken($this->editor())
            ->postJson(route('api.v1.admin.pages.store'), [
                'title' => 'About us',
                'content' => '<p>Hello</p><script>alert("xss")</script>',
            ])->assertCreated();

        $content = (string) Page::query()->where('slug', 'about-us')->value('content');

        $this->assertStringNotContainsString('<script', $content);
        $this->assertStringContainsString('<p>Hello</p>', $content);
    }

    public function test_questions_are_published_in_the_order_staff_choose(): void
    {
        $token = $this->editor();

        $this->withToken($token)->postJson(route('api.v1.admin.faqs.store'), [
            'question' => 'Second question', 'answer' => 'Answer', 'position' => 2, 'group' => 'Delivery',
        ])->assertCreated();

        $hidden = $this->withToken($token)->postJson(route('api.v1.admin.faqs.store'), [
            'question' => 'Not ready yet', 'answer' => 'Answer', 'position' => 1, 'is_active' => false,
        ])->assertCreated()->json('data.id');

        $this->withToken($token)->postJson(route('api.v1.admin.faqs.store'), [
            'question' => 'First question', 'answer' => 'Answer', 'position' => 0, 'group' => 'Delivery',
        ])->assertCreated();

        $this->getJson(route('api.v1.catalog.faqs.index'))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.question', 'First question')
            ->assertJsonPath('data.1.question', 'Second question');

        $this->assertNotNull($hidden);
    }

    public function test_the_contact_form_takes_a_message_and_staff_can_read_it(): void
    {
        $this->postJson(route('api.v1.contact.store'), [
            'name' => 'Rafi Ahmed',
            'phone' => '01712345678',
            'subject' => 'Where is my order?',
            'message' => 'I ordered last week.',
        ])->assertCreated();

        $token = $this->editor();

        $id = $this->withToken($token)
            ->getJson(route('api.v1.admin.contact-messages.index'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Rafi Ahmed')
            ->assertJsonPath('meta.unread', 1)
            ->json('data.0.id');

        // Opening it marks it read.
        $this->withToken($token)->getJson(route('api.v1.admin.contact-messages.show', $id))
            ->assertOk()
            ->assertJsonPath('data.is_read', true);

        $this->assertSame(0, ContactMessage::query()->where('is_read', false)->count());

        // The sender's address is hashed, never stored as typed.
        $this->assertNotNull(ContactMessage::query()->whereKey($id)->sole()->ip_hash);
    }

    public function test_the_contact_form_needs_a_way_of_answering_and_refuses_a_bot(): void
    {
        $this->postJson(route('api.v1.contact.store'), [
            'name' => 'Rafi Ahmed',
            'message' => 'No way to reach me.',
        ])->assertUnprocessable()->assertJsonValidationErrors(['email', 'phone']);

        $this->postJson(route('api.v1.contact.store'), [
            'name' => 'Definitely a person',
            'email' => 'bot@example.com',
            'message' => 'Buy my thing.',
            'website' => 'http://spam.example.com',
        ])->assertUnprocessable()->assertJsonValidationErrors(['website']);

        $this->assertSame(0, ContactMessage::query()->count());
    }

    public function test_subscribing_twice_says_the_same_thing_and_adds_one_row(): void
    {
        $this->postJson(route('api.v1.newsletter.subscribe'), ['email' => 'rafi@example.com'])->assertAccepted();
        $this->postJson(route('api.v1.newsletter.subscribe'), ['email' => 'rafi@example.com'])->assertAccepted();

        $this->assertSame(1, NewsletterSubscriber::query()->count());
    }

    public function test_unsubscribing_works_from_the_link_alone_and_subscribing_again_undoes_it(): void
    {
        $this->postJson(route('api.v1.newsletter.subscribe'), ['email' => 'rafi@example.com'])->assertAccepted();

        $subscriber = NewsletterSubscriber::query()->sole();

        $this->postJson(route('api.v1.newsletter.unsubscribe'), ['token' => $subscriber->token])->assertOk();

        $this->assertFalse($subscriber->refresh()->isSubscribed());

        // A stale or wrong token is answered the same way, so nothing is
        // learned from trying.
        $this->postJson(route('api.v1.newsletter.unsubscribe'), ['token' => 'nonsense'])->assertOk();

        $this->postJson(route('api.v1.newsletter.subscribe'), ['email' => 'rafi@example.com'])->assertAccepted();

        $this->assertTrue($subscriber->refresh()->isSubscribed());
    }

    public function test_a_campaign_goes_only_to_people_still_on_the_list(): void
    {
        $this->postJson(route('api.v1.newsletter.subscribe'), ['email' => 'stays@example.com'])->assertAccepted();
        $this->postJson(route('api.v1.newsletter.subscribe'), ['email' => 'leaves@example.com'])->assertAccepted();

        $left = NewsletterSubscriber::query()->where('email', 'leaves@example.com')->sole();
        $this->postJson(route('api.v1.newsletter.unsubscribe'), ['token' => $left->token])->assertOk();

        $token = $this->marketer();

        $id = $this->withToken($token)
            ->postJson(route('api.v1.admin.newsletter.campaigns.store'), [
                'subject' => 'Eid offers',
                'body' => 'Up to 40% off this week.',
            ])->assertCreated()->json('data.id');

        $this->withToken($token)
            ->postJson(route('api.v1.admin.newsletter.campaigns.send', $id))
            ->assertOk();

        Notification::assertCount(1);
        Notification::assertSentOnDemand(NewsletterMessage::class);

        $campaign = NewsletterCampaign::query()->whereKey($id)->sole();

        $this->assertSame(CampaignStatus::Sent, $campaign->status);
        $this->assertSame(1, $campaign->sent_count);
    }

    public function test_a_campaign_that_has_gone_out_cannot_be_edited_or_sent_again(): void
    {
        $this->postJson(route('api.v1.newsletter.subscribe'), ['email' => 'rafi@example.com'])->assertAccepted();

        $token = $this->marketer();

        $id = $this->withToken($token)
            ->postJson(route('api.v1.admin.newsletter.campaigns.store'), ['subject' => 'Sale', 'body' => 'Body'])
            ->assertCreated()->json('data.id');

        $this->withToken($token)->postJson(route('api.v1.admin.newsletter.campaigns.send', $id))->assertOk();

        $this->asFreshRequest()->withToken($token)
            ->putJson(route('api.v1.admin.newsletter.campaigns.update', $id), ['subject' => 'Changed'])
            ->assertStatus(409);

        $this->asFreshRequest()->withToken($token)
            ->postJson(route('api.v1.admin.newsletter.campaigns.send', $id))
            ->assertStatus(409);

        Notification::assertCount(1);
    }

    public function test_the_sitemap_lists_what_is_worth_indexing(): void
    {
        $product = \App\Models\Product::factory()->create(['name' => 'Indexed product']);
        \App\Models\Product::factory()->create(['name' => 'Draft product', 'status' => 'draft']);

        $this->withToken($this->editor())
            ->postJson(route('api.v1.admin.pages.store'), ['title' => 'About us', 'content' => '<p>Hi</p>'])
            ->assertCreated();

        $this->getJson(route('api.v1.catalog.sitemap'))
            ->assertOk()
            ->assertJsonPath('data.type', 'products')
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.slug', $product->slug)
            ->assertJsonPath('data.has_more', false);

        $this->getJson(route('api.v1.catalog.sitemap', ['type' => 'pages']))
            ->assertOk()
            ->assertJsonPath('data.items.0.slug', 'about-us');
    }

    public function test_content_and_marketing_need_their_permissions(): void
    {
        $token = $this->tokenFor(User::factory()->withPermissions(PermissionName::ProductsView)->create());

        $this->withToken($token)->getJson(route('api.v1.admin.pages.index'))->assertForbidden();
        $this->withToken($token)->getJson(route('api.v1.admin.faqs.index'))->assertForbidden();
        $this->withToken($token)->getJson(route('api.v1.admin.contact-messages.index'))->assertForbidden();
        $this->withToken($token)->getJson(route('api.v1.admin.newsletter.subscribers'))->assertForbidden();

        // Reading content does not mean being able to write it.
        $reader = $this->tokenFor(User::factory()->withPermissions(PermissionName::ContentView)->create());

        $this->asFreshRequest()->withToken($reader)->getJson(route('api.v1.admin.pages.index'))->assertOk();
        $this->withToken($reader)->postJson(route('api.v1.admin.pages.store'), ['title' => 'Nope'])->assertForbidden();
    }
}
