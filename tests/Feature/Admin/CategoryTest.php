<?php

namespace Tests\Feature\Admin;

use App\Enums\PermissionName;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Tests\ApiTestCase;

class CategoryTest extends ApiTestCase
{
    protected function manager(): string
    {
        return $this->tokenFor(User::factory()->withPermissions(
            PermissionName::CategoriesView,
            PermissionName::CategoriesCreate,
            PermissionName::CategoriesUpdate,
            PermissionName::CategoriesDelete,
        )->create());
    }

    public function test_categories_nest_to_any_depth_and_list_as_an_indented_tree(): void
    {
        $token = $this->manager();

        $safety = $this->withToken($token)->postJson(route('api.v1.admin.categories.store'), ['name' => 'Fire Safety'])
            ->assertCreated()->json('data.id');
        $extinguishers = $this->withToken($token)->postJson(route('api.v1.admin.categories.store'), ['name' => 'Extinguishers', 'parent_id' => $safety])
            ->assertCreated()->json('data.id');
        $this->withToken($token)->postJson(route('api.v1.admin.categories.store'), ['name' => 'CO2', 'parent_id' => $extinguishers])
            ->assertCreated();
        $this->withToken($token)->postJson(route('api.v1.admin.categories.store'), ['name' => 'Fasteners'])
            ->assertCreated();

        $this->withToken($token)->getJson(route('api.v1.admin.categories.index'))
            ->assertOk()
            ->assertJsonPath('data.*.name', ['Fire Safety', 'Extinguishers', 'CO2', 'Fasteners'])
            ->assertJsonPath('data.*.depth', [0, 1, 2, 0]);
    }

    public function test_a_bangla_name_gets_a_usable_slug(): void
    {
        $this->withToken($this->manager())
            ->postJson(route('api.v1.admin.categories.store'), ['name' => 'অগ্নি নির্বাপক'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'অগ্নি নির্বাপক')
            ->assertJsonPath('data.slug', 'ogni-nirwapk');
    }

    public function test_a_category_moves_with_everything_under_it(): void
    {
        $a = Category::factory()->create(['name' => 'A']);
        $b = Category::factory()->create(['name' => 'B']);
        $child = Category::factory()->create(['name' => 'A1', 'parent_id' => $a->id]);
        Category::factory()->create(['name' => 'A1x', 'parent_id' => $child->id]);

        $this->withToken($this->manager())
            ->putJson(route('api.v1.admin.categories.move', $child), ['parent_id' => $b->id])
            ->assertOk()
            ->assertJsonPath('data.parent_id', $b->id);

        $this->assertSame(['A1', 'A1x'], Category::tree()->descendantsOf($b->id)->pluck('name')->all());
        $this->assertSame([], Category::tree()->descendantsOf($a->id)->pluck('name')->all());
    }

    public function test_siblings_can_be_reordered(): void
    {
        Category::factory()->create(['name' => 'First']);
        Category::factory()->create(['name' => 'Second']);
        $third = Category::factory()->create(['name' => 'Third']);
        $token = $this->manager();

        $this->withToken($token)->putJson(route('api.v1.admin.categories.move', $third), ['parent_id' => null, 'position' => 0])->assertOk();

        $this->withToken($token)->getJson(route('api.v1.admin.categories.index'))
            ->assertJsonPath('data.*.name', ['Third', 'First', 'Second']);
    }

    public function test_a_category_moves_to_a_new_parent_at_a_chosen_position(): void
    {
        $first = Category::factory()->create(['name' => 'First']);
        Category::factory()->create(['name' => 'Second']);

        $parent = Category::factory()->create(['name' => 'Parent']);
        $child = Category::factory()->create(['name' => 'Child', 'parent_id' => $parent->id]);

        $token = $this->manager();

        // Changing parent *and* position at once: inserting next to a sibling
        // reads that sibling's own parent, which is the case the reordering
        // test above never reaches because those categories already share one.
        $this->withToken($token)
            ->putJson(route('api.v1.admin.categories.move', $child), ['parent_id' => null, 'position' => 0])
            ->assertOk();

        $this->withToken($token)->getJson(route('api.v1.admin.categories.index'))
            ->assertJsonPath('data.*.name', ['Child', 'First', 'Second', 'Parent']);

        // And back under a parent, in front of an existing child.
        $sibling = Category::factory()->create(['name' => 'Sibling', 'parent_id' => $first->id]);

        $this->withToken($token)
            ->putJson(route('api.v1.admin.categories.move', $child), ['parent_id' => $first->id, 'position' => 0])
            ->assertOk();

        $this->assertSame(
            ['Child', 'Sibling'],
            Category::tree()->descendantsOf($first->id)->pluck('name')->all(),
        );

        $this->assertNotNull($sibling->id);
    }

    public function test_a_category_cannot_be_moved_inside_itself(): void
    {
        $parent = Category::factory()->create();
        $child = Category::factory()->create(['parent_id' => $parent->id]);
        $token = $this->manager();

        $this->withToken($token)->putJson(route('api.v1.admin.categories.move', $parent), ['parent_id' => $child->id])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'CATEGORY_CYCLE');

        $this->withToken($token)->putJson(route('api.v1.admin.categories.move', $parent), ['parent_id' => $parent->id])
            ->assertJsonPath('code', 'CATEGORY_CYCLE');
    }

    public function test_only_an_empty_category_can_be_deleted(): void
    {
        $parent = Category::factory()->create();
        $child = Category::factory()->create(['parent_id' => $parent->id]);
        Product::factory()->create(['category_id' => $child->id]);
        $token = $this->manager();

        $this->withToken($token)->deleteJson(route('api.v1.admin.categories.destroy', $parent))
            ->assertStatus(409)
            ->assertJsonPath('code', 'CATEGORY_NOT_EMPTY');

        $this->withToken($token)->deleteJson(route('api.v1.admin.categories.destroy', $child))
            ->assertJsonPath('code', 'CATEGORY_NOT_EMPTY');

        $empty = Category::factory()->create();

        $this->withToken($token)->deleteJson(route('api.v1.admin.categories.destroy', $empty))->assertNoContent();
        $this->assertSoftDeleted($empty);
    }

    public function test_the_vat_rate_is_validated(): void
    {
        $this->withToken($this->manager())
            ->postJson(route('api.v1.admin.categories.store'), ['name' => 'X', 'vat_rate_bp' => 10001])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['vat_rate_bp']);
    }

    public function test_managing_categories_requires_permission(): void
    {
        $viewer = User::factory()->withPermissions(PermissionName::CategoriesView)->create();

        $this->withToken($this->tokenFor($viewer))
            ->postJson(route('api.v1.admin.categories.store'), ['name' => 'X'])
            ->assertForbidden();
    }
}
