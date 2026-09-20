<?php

namespace Tests\Feature\Shop;

use App\Enums\PermissionName;
use App\Models\Banner;
use App\Models\Category;
use App\Models\HomeSection;
use App\Models\Media;
use App\Models\Product;
use App\Models\User;
use Tests\ApiTestCase;

/**
 * The front page: what the owner arranges in the back office is what shoppers
 * get, at once, and in one query when it is warm.
 */
class HomePageTest extends ApiTestCase
{
    protected function product(string $name, bool $featured = false, int $price = 100_000): Product
    {
        $product = Product::factory()->create(['name' => $name, 'is_featured' => $featured]);
        $product->variants()->firstOrFail()->forceFill(['price' => $price, 'stock' => 10])->save();

        return $product;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function section(string $type, array $attributes = []): HomeSection
    {
        $section = new HomeSection;
        $section->forceFill(['type' => $type] + $attributes)->save();

        return $section;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function banner(array $attributes = []): Banner
    {
        $banner = new Banner;
        $banner->forceFill($attributes)->save();

        $media = new Media;
        $media->forceFill([
            'driver' => 'local',
            'path' => 'banners/test.webp',
            'url' => 'http://localhost/storage/banners/test.webp',
            'sizes' => ['full' => 'http://localhost/storage/banners/test.webp'],
            'mime_type' => 'image/webp',
            'size_bytes' => 100,
            'model_type' => $banner->getMorphClass(),
            'model_id' => $banner->id,
            'collection' => 'banner',
        ])->save();

        return $banner;
    }

    protected function editor(): string
    {
        return $this->tokenFor(User::factory()->withPermissions(
            PermissionName::StorefrontView,
            PermissionName::StorefrontUpdate,
        )->create());
    }

    public function test_the_home_page_returns_the_sections_the_owner_set_up_in_order(): void
    {
        $this->product('Fire extinguisher', featured: true);
        $this->banner(['title' => 'Eid sale', 'position' => 0]);

        $this->section('featured', ['title' => 'Our picks', 'position' => 1]);
        $this->section('slider', ['position' => 0]);

        $this->getJson(route('api.v1.catalog.home'))
            ->assertOk()
            ->assertJsonPath('data.sections.0.type', 'slider')
            ->assertJsonPath('data.sections.0.banners.0.title', 'Eid sale')
            ->assertJsonPath('data.sections.1.type', 'featured')
            ->assertJsonPath('data.sections.1.title', 'Our picks')
            ->assertJsonPath('data.sections.1.products.0.name', 'Fire extinguisher');
    }

    public function test_a_section_with_nothing_in_it_is_left_off_rather_than_shown_empty(): void
    {
        $this->product('Ordinary product');
        $this->section('featured');
        $this->section('newsletter');

        $this->getJson(route('api.v1.catalog.home'))
            ->assertOk()
            // Nothing is featured, so that row does not appear at all; the
            // newsletter row has no contents by nature and does.
            ->assertJsonCount(1, 'data.sections')
            ->assertJsonPath('data.sections.0.type', 'newsletter');
    }

    public function test_a_custom_section_shows_exactly_what_was_picked_in_that_order(): void
    {
        $first = $this->product('Second in the catalogue');
        $second = $this->product('First on the page');

        $token = $this->editor();

        $this->withToken($token)
            ->postJson(route('api.v1.admin.home-sections.store'), [
                'type' => 'custom',
                'title' => 'Hand picked',
                'item_ids' => [$second->id, $first->id],
            ])->assertCreated();

        $this->getJson(route('api.v1.catalog.home'))
            ->assertOk()
            ->assertJsonPath('data.sections.0.products.0.name', 'First on the page')
            ->assertJsonPath('data.sections.0.products.1.name', 'Second in the catalogue');
    }

    public function test_a_hidden_product_drops_out_of_a_hand_picked_row(): void
    {
        $shown = $this->product('Still for sale');
        $pulled = $this->product('Taken off sale');

        $this->withToken($this->editor())
            ->postJson(route('api.v1.admin.home-sections.store'), [
                'type' => 'custom',
                'item_ids' => [$shown->id, $pulled->id],
            ])->assertCreated();

        $this->getJson(route('api.v1.catalog.home'))->assertJsonCount(2, 'data.sections.0.products');

        $pulled->forceFill(['status' => 'hidden'])->save();

        $this->getJson(route('api.v1.catalog.home'))
            ->assertJsonCount(1, 'data.sections.0.products')
            ->assertJsonPath('data.sections.0.products.0.name', 'Still for sale');
    }

    public function test_a_category_section_draws_from_that_category_and_its_children(): void
    {
        $parent = Category::factory()->create(['name' => 'Safety']);
        $child = Category::factory()->create(['name' => 'Extinguishers', 'parent_id' => $parent->id]);

        $inChild = $this->product('Child product');
        $inChild->forceFill(['category_id' => $child->id])->save();

        $elsewhere = $this->product('Unrelated product');

        $this->withToken($this->editor())
            ->postJson(route('api.v1.admin.home-sections.store'), [
                'type' => 'category',
                'settings' => ['category_id' => $parent->id, 'limit' => 10],
            ])->assertCreated();

        $response = $this->getJson(route('api.v1.catalog.home'))->assertOk();

        $names = array_column($response->json('data.sections.0.products'), 'name');

        $this->assertContains('Child product', $names);
        $this->assertNotContains('Unrelated product', $names);
    }

    public function test_a_category_section_must_name_its_category(): void
    {
        $this->withToken($this->editor())
            ->postJson(route('api.v1.admin.home-sections.store'), ['type' => 'category'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['settings.category_id']);
    }

    public function test_the_page_shows_a_change_at_once_and_costs_little_when_warm(): void
    {
        $this->product('Featured thing', featured: true);
        $section = $this->section('featured', ['title' => 'Before']);

        $this->getJson(route('api.v1.catalog.home'))->assertJsonPath('data.sections.0.title', 'Before');

        $this->withToken($this->editor())
            ->putJson(route('api.v1.admin.home-sections.update', $section), ['title' => 'After'])
            ->assertOk();

        $this->getJson(route('api.v1.catalog.home'))->assertJsonPath('data.sections.0.title', 'After');

        // Warm: the shape comes from the cache, and only the live prices and
        // stock are read.
        $this->assertQueryCountAtMost(6, function (): void {
            $this->getJson(route('api.v1.catalog.home'))->assertOk();
        });
    }

    public function test_a_scheduled_banner_appears_when_it_is_due(): void
    {
        $this->section('slider');
        $this->banner(['title' => 'Later', 'starts_at' => now()->addHour(), 'ends_at' => now()->addDay()]);

        $this->getJson(route('api.v1.catalog.home'))->assertJsonCount(0, 'data.sections');

        $this->travelTo(now()->addHours(2));

        $this->getJson(route('api.v1.catalog.home'))
            ->assertJsonPath('data.sections.0.banners.0.title', 'Later');
    }

    public function test_sections_can_be_reordered(): void
    {
        $this->product('Featured thing', featured: true);

        $featured = $this->section('featured', ['position' => 0]);
        $newsletter = $this->section('newsletter', ['position' => 1]);

        $token = $this->editor();

        $this->withToken($token)
            ->putJson(route('api.v1.admin.home-sections.reorder'), ['ids' => [$newsletter->id, $featured->id]])
            ->assertOk()
            ->assertJsonPath('data.0.id', $newsletter->id);

        $this->getJson(route('api.v1.catalog.home'))
            ->assertJsonPath('data.sections.0.type', 'newsletter')
            ->assertJsonPath('data.sections.1.type', 'featured');
    }

    public function test_the_home_page_editor_needs_its_permissions(): void
    {
        $token = $this->tokenFor(User::factory()->withPermissions(PermissionName::ProductsView)->create());

        $this->withToken($token)->getJson(route('api.v1.admin.home-sections.index'))->assertForbidden();
        $this->withToken($token)->postJson(route('api.v1.admin.home-sections.store'), ['type' => 'featured'])->assertForbidden();
        $this->withToken($token)->getJson(route('api.v1.admin.banners.index'))->assertForbidden();
    }
}
