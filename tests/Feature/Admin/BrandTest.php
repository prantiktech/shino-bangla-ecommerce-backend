<?php

namespace Tests\Feature\Admin;

use App\Enums\PermissionName;
use App\Models\Brand;
use App\Models\Media;
use App\Models\Product;
use App\Models\User;
use Spatie\Activitylog\Models\Activity;
use Tests\ApiTestCase;

class BrandTest extends ApiTestCase
{
    protected function manager(): string
    {
        return $this->tokenFor(User::factory()->withPermissions(
            PermissionName::BrandsView,
            PermissionName::BrandsCreate,
            PermissionName::BrandsUpdate,
            PermissionName::BrandsDelete,
        )->create());
    }

    public function test_a_brand_is_created_with_its_logo(): void
    {
        $logo = Media::factory()->create();

        $this->withToken($this->manager())
            ->postJson(route('api.v1.admin.brands.store'), [
                'name' => 'Naffco',
                'description' => 'Fire safety equipment',
                'logo_image_id' => $logo->id,
                'seo_title' => 'Naffco fire extinguishers',
            ])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'naffco')
            ->assertJsonPath('data.logo.id', $logo->id)
            ->assertJsonPath('data.seo_title', 'Naffco fire extinguishers');

        $this->assertSame('logo', $logo->refresh()->collection);
    }

    public function test_an_image_already_used_elsewhere_is_refused(): void
    {
        $used = Media::factory()->create();
        $other = Brand::factory()->create();
        $used->forceFill(['model_type' => 'brand', 'model_id' => $other->id, 'collection' => 'logo'])->save();

        $this->withToken($this->manager())
            ->postJson(route('api.v1.admin.brands.store'), ['name' => 'Naffco', 'logo_image_id' => $used->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['logo_image_id']);
    }

    public function test_slugs_stay_unique_and_a_deleted_brands_slug_is_reused(): void
    {
        $token = $this->manager();

        $first = $this->withToken($token)->postJson(route('api.v1.admin.brands.store'), ['name' => 'Naffco'])->json('data');
        $this->withToken($token)->postJson(route('api.v1.admin.brands.store'), ['name' => 'Naffco'])
            ->assertJsonPath('data.slug', 'naffco-2');

        $this->withToken($token)->deleteJson(route('api.v1.admin.brands.destroy', $first['id']))->assertNoContent();

        $this->withToken($token)->postJson(route('api.v1.admin.brands.store'), ['name' => 'Naffco'])
            ->assertJsonPath('data.slug', 'naffco');
    }

    public function test_a_brand_with_products_cannot_be_deleted(): void
    {
        $brand = Brand::factory()->create();
        Product::factory()->create(['brand_id' => $brand->id]);

        $this->withToken($this->manager())
            ->deleteJson(route('api.v1.admin.brands.destroy', $brand))
            ->assertStatus(409)
            ->assertJsonPath('code', 'BRAND_IN_USE');

        $this->assertNotSoftDeleted($brand);
    }

    public function test_brand_edits_are_recorded_with_old_and_new_values(): void
    {
        $brand = Brand::factory()->create(['name' => 'Old Name']);

        $this->withToken($this->manager())
            ->putJson(route('api.v1.admin.brands.update', $brand), ['name' => 'New Name'])
            ->assertOk()
            ->assertJsonPath('data.name', 'New Name');

        $activity = Activity::query()->where('event', 'updated')->where('subject_type', 'brand')->sole();

        $this->assertSame('admin', $activity->log_name);
        $changes = $activity->attribute_changes;
        $this->assertNotNull($changes);
        $this->assertSame(['name' => 'Old Name'], $changes->get('old'));
        $this->assertSame(['name' => 'New Name'], $changes->get('attributes'));
        $this->assertNotNull($activity->causer_id);
        $this->assertNotNull($activity->properties?->get('request_id'));
    }

    public function test_brands_list_with_product_counts_in_display_order(): void
    {
        Brand::factory()->create(['name' => 'Zeta', 'sort_order' => 1]);
        $alpha = Brand::factory()->create(['name' => 'Alpha', 'sort_order' => 2]);
        Product::factory()->count(2)->create(['brand_id' => $alpha->id]);

        $this->withToken($this->manager())
            ->getJson(route('api.v1.admin.brands.index'))
            ->assertOk()
            ->assertJsonPath('data.*.name', ['Zeta', 'Alpha'])
            ->assertJsonPath('data.1.products_count', 2);
    }

    public function test_managing_brands_requires_permission(): void
    {
        $user = User::factory()->withPermissions(PermissionName::ProductsView)->create();

        $this->withToken($this->tokenFor($user))->getJson(route('api.v1.admin.brands.index'))->assertForbidden();
    }
}
