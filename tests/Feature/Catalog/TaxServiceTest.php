<?php

namespace Tests\Feature\Catalog;

use App\Enums\SettingKey;
use App\Models\Category;
use App\Services\Settings\SettingsRepository;
use App\Services\Tax\TaxService;
use Tests\ApiTestCase;

class TaxServiceTest extends ApiTestCase
{
    public function test_a_category_inherits_the_nearest_rate_set_above_it(): void
    {
        $safety = Category::factory()->create(['vat_rate_bp' => 1500]);
        $extinguishers = Category::factory()->create(['parent_id' => $safety->id]);
        $co2 = Category::factory()->create(['parent_id' => $extinguishers->id]);
        $exempt = Category::factory()->create(['parent_id' => $extinguishers->id, 'vat_rate_bp' => 0]);
        $exemptChild = Category::factory()->create(['parent_id' => $exempt->id]);

        $tax = app(TaxService::class);

        $this->assertSame(1500, $tax->rateForCategory($co2->id));
        $this->assertSame(0, $tax->rateForCategory($exempt->id));
        $this->assertSame(0, $tax->rateForCategory($exemptChild->id), 'An explicit 0% is a rate, not "unset".');
    }

    public function test_the_store_default_applies_where_no_category_sets_a_rate(): void
    {
        $category = Category::factory()->create();
        $settings = app(SettingsRepository::class);
        $tax = app(TaxService::class);

        $this->assertSame(0, $tax->rateForCategory($category->id));

        $settings->update([SettingKey::DefaultVatRate->value => 750]);

        $this->assertSame(750, $tax->rateForCategory($category->id));
    }

    public function test_changing_a_rate_takes_effect_immediately(): void
    {
        $parent = Category::factory()->create(['vat_rate_bp' => 1500]);
        $child = Category::factory()->create(['parent_id' => $parent->id]);
        $tax = app(TaxService::class);

        $this->assertSame(1500, $tax->rateForCategory($child->id));

        $parent->update(['vat_rate_bp' => 500]);

        $this->assertSame(500, $tax->rateForCategory($child->id));
    }

    public function test_vat_is_rounded_to_the_poisha(): void
    {
        $this->assertSame(15_000, app(TaxService::class)->vatOn(100_000, 1500));
        $this->assertSame(2, app(TaxService::class)->vatOn(10, 1500));
    }
}
