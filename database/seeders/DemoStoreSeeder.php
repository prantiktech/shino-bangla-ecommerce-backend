<?php

namespace Database\Seeders;

use App\Enums\HomeSectionType;
use App\Enums\RoleName;
use App\Enums\SettingKey;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\HomeSection;
use App\Models\Location;
use App\Models\OptionType;
use App\Models\Page;
use App\Models\Product;
use App\Models\ShippingZone;
use App\Models\User;
use App\Services\Catalog\ProductWriter;
use App\Services\Settings\SettingsRepository;
use Illuminate\Database\Seeder;

/**
 * A small shop that can be walked through end to end.
 *
 * This is for trying the API by hand - in Postman or anything else - not for
 * measuring anything: {@see BenchmarkCatalogSeeder} is what fills the
 * catalogue with ten thousand products. Here there are a handful, chosen to
 * cover the cases that actually differ: a product sold in one form, products
 * sold in several sizes, one that is out of stock, one on offer, one VAT-free
 * category and one at the standard rate.
 *
 * Everything is created through the same services the admin API uses, so what
 * appears here is exactly what the back office would have produced.
 *
 * Safe to run more than once: it finds what it already made rather than
 * making it again.
 */
class DemoStoreSeeder extends Seeder
{
    /** The password on every demo account. Local use only. */
    public const string PASSWORD = 'Demo-Password-1!';

    public function run(): void
    {
        $this->call(RolePermissionSeeder::class);

        if (Location::query()->count() === 0) {
            $this->call(BangladeshLocationSeeder::class);
        }

        $this->settings();
        $this->delivery();
        $this->catalogue();
        $this->discounts();
        $this->frontPage();
        $this->pages();
        $customer = $this->customer();

        $this->command?->newLine();
        $this->command?->info('The demo shop is ready.');
        $this->command?->table(['What', 'Value'], [
            ['Customer', $customer->email.'  /  '.self::PASSWORD],
            ['Customer mobile', $customer->phone],
            ['Products', (string) Product::query()->count()],
            ['Coupon (10% off)', 'DEMO10'],
            ['Coupon (৳100 off over ৳1,000)', 'FLAT100'],
        ]);
    }

    /**
     * VAT on, cash on delivery on, card payments off - the shop the client is
     * actually opening with.
     */
    protected function settings(): void
    {
        app(SettingsRepository::class)->update([
            SettingKey::StoreName->value => 'Demo Safety Store',
            SettingKey::StoreEmail->value => 'shop@example.com',
            SettingKey::StorePhone->value => '+8801700000000',
            SettingKey::StoreAddress->value => "12/A Motijheel\nDhaka 1000",
            SettingKey::DefaultVatRate->value => 1500,
            SettingKey::VatOnShipping->value => false,
            SettingKey::CashOnDeliveryEnabled->value => true,
            SettingKey::BankTransferEnabled->value => true,
            SettingKey::LowStockThreshold->value => 5,
        ]);
    }

    /**
     * Two zones, because the interesting case is a shopper in Dhaka paying
     * less than one in Sylhet.
     */
    protected function delivery(): void
    {
        if (ShippingZone::query()->count() > 0) {
            return;
        }

        $dhaka = ShippingZone::query()->create([
            'name' => 'Inside Dhaka',
            'type' => 'inside_city',
            'rate_basis' => 'flat',
            'delivery_days_min' => 1,
            'delivery_days_max' => 2,
            'free_above' => 500_000,
        ]);

        $dhaka->rates()->create(['range_from' => 0, 'charge' => 6_000]);

        $district = Location::query()->where('level', 'district')->where('name', 'Dhaka')->first();

        if ($district !== null) {
            $dhaka->locations()->attach($district->id);
        }

        $rest = ShippingZone::query()->create([
            'name' => 'Outside Dhaka',
            'type' => 'outside_city',
            'rate_basis' => 'flat',
            'delivery_days_min' => 3,
            'delivery_days_max' => 5,
            'is_default' => true,
        ]);

        $rest->rates()->create(['range_from' => 0, 'charge' => 12_000]);
    }

    protected function catalogue(): void
    {
        if (Product::query()->count() > 0) {
            $this->command?->info('Products already exist; leaving the catalogue alone.');

            return;
        }

        $weight = OptionType::query()->firstOrCreate(['name' => 'Weight']);
        $size = OptionType::query()->firstOrCreate(['name' => 'Size']);

        $safety = $this->category('Safety equipment', vatRateBp: 1500);
        $extinguishers = $this->category('Fire extinguishers', parent: $safety);
        $alarms = $this->category('Alarms & detectors', parent: $safety);
        $hardware = $this->category('Hardware', vatRateBp: 1500);
        $fasteners = $this->category('Nuts & bolts', parent: $hardware);

        // Books are zero-rated here, to give the VAT code something to do.
        $manuals = $this->category('Safety manuals', vatRateBp: 0);

        $writer = app(ProductWriter::class);

        $writer->create([
            'name' => 'ABC Dry Powder Fire Extinguisher',
            'category_id' => $extinguishers->id,
            'short_description' => 'For wood, liquid and electrical fires. Refillable steel body.',
            'description' => '<p>A general purpose extinguisher suitable for homes, shops and vehicles. Comes with a wall bracket and a pressure gauge.</p>',
            'status' => 'active',
            'is_featured' => true,
            'option_type_id' => $weight->id,
            'variants' => [
                ['value' => '1', 'unit' => 'kg', 'sku' => 'FE-ABC-1KG', 'price' => 95_000, 'cost_price' => 62_000, 'stock' => 40, 'weight_grams' => 1_600],
                ['value' => '2', 'unit' => 'kg', 'sku' => 'FE-ABC-2KG', 'price' => 165_000, 'cost_price' => 110_000, 'stock' => 25, 'weight_grams' => 3_000],
                ['value' => '5', 'unit' => 'kg', 'sku' => 'FE-ABC-5KG', 'price' => 385_000, 'discount_price' => 349_000, 'cost_price' => 255_000, 'stock' => 12, 'weight_grams' => 7_400],
            ],
        ]);

        $writer->create([
            'name' => 'CO2 Fire Extinguisher',
            'category_id' => $extinguishers->id,
            'short_description' => 'Leaves no residue. For server rooms and kitchens.',
            'status' => 'active',
            'is_trending' => true,
            'option_type_id' => $weight->id,
            'variants' => [
                ['value' => '2', 'unit' => 'kg', 'sku' => 'FE-CO2-2KG', 'price' => 425_000, 'cost_price' => 290_000, 'stock' => 8, 'weight_grams' => 6_200],
                ['value' => '4.5', 'unit' => 'kg', 'sku' => 'FE-CO2-45KG', 'price' => 690_000, 'cost_price' => 470_000, 'stock' => 4, 'weight_grams' => 12_000],
            ],
        ]);

        // Bangla, so the frontend and the invoice can be checked with it.
        $writer->create([
            'name' => 'অগ্নি নির্বাপক যন্ত্র (পানি)',
            'category_id' => $extinguishers->id,
            'short_description' => 'কাঠ, কাগজ ও কাপড়ের আগুনের জন্য।',
            'status' => 'active',
            'option_type_id' => $weight->id,
            'variants' => [
                ['value' => '৬', 'unit' => 'লিটার', 'sku' => 'FE-H2O-6L', 'price' => 275_000, 'cost_price' => 180_000, 'stock' => 15, 'weight_grams' => 8_500],
            ],
        ]);

        $writer->create([
            'name' => 'Smoke Detector (Photoelectric)',
            'category_id' => $alarms->id,
            'short_description' => 'Battery powered, 85 dB alarm, ten year sensor.',
            'status' => 'active',
            'is_new_arrival' => true,
            'variants' => [
                ['sku' => 'SD-PH-01', 'price' => 145_000, 'cost_price' => 92_000, 'stock' => 60, 'weight_grams' => 300],
            ],
        ]);

        // Deliberately out of stock: the cart and checkout should refuse it.
        $writer->create([
            'name' => 'Emergency Exit Light',
            'category_id' => $alarms->id,
            'short_description' => 'Rechargeable, three hours of backup.',
            'status' => 'active',
            'variants' => [
                ['sku' => 'EL-EXIT-01', 'price' => 210_000, 'cost_price' => 140_000, 'stock' => 0, 'weight_grams' => 900],
            ],
        ]);

        $writer->create([
            'name' => 'Stainless Steel Hex Bolt',
            'category_id' => $fasteners->id,
            'short_description' => 'Grade 304. Sold by the box of 100.',
            'status' => 'active',
            'is_best_seller' => true,
            'option_type_id' => $size->id,
            'variants' => [
                ['value' => 'M6', 'sku' => 'BOLT-SS-M6', 'price' => 42_000, 'cost_price' => 26_000, 'stock' => 200, 'weight_grams' => 1_200, 'min_order_qty' => 1, 'max_order_qty' => 20],
                ['value' => 'M8', 'sku' => 'BOLT-SS-M8', 'price' => 58_000, 'cost_price' => 36_000, 'stock' => 150, 'weight_grams' => 1_900],
                ['value' => 'M10', 'sku' => 'BOLT-SS-M10', 'price' => 76_000, 'cost_price' => 49_000, 'stock' => 3, 'weight_grams' => 2_600],
            ],
        ]);

        $writer->create([
            'name' => 'Galvanised Nut & Washer Set',
            'category_id' => $fasteners->id,
            'short_description' => 'Mixed sizes, 500 pieces.',
            'status' => 'active',
            'variants' => [
                ['sku' => 'NUT-GV-SET', 'price' => 89_000, 'cost_price' => 55_000, 'stock' => 35, 'weight_grams' => 2_400],
            ],
        ]);

        $writer->create([
            'name' => 'Fire Safety Handbook',
            'category_id' => $manuals->id,
            'short_description' => 'Zero-rated: useful for checking the VAT arithmetic.',
            'status' => 'active',
            'variants' => [
                ['sku' => 'BOOK-FS-01', 'price' => 65_000, 'cost_price' => 40_000, 'stock' => 50, 'weight_grams' => 450],
            ],
        ]);

        // A draft, so it can be confirmed that the storefront hides it.
        $writer->create([
            'name' => 'Not Yet On Sale (draft)',
            'category_id' => $hardware->id,
            'status' => 'draft',
            'variants' => [
                ['sku' => 'DRAFT-01', 'price' => 100_000, 'stock' => 10],
            ],
        ]);
    }

    protected function category(string $name, ?Category $parent = null, ?int $vatRateBp = null): Category
    {
        $category = Category::query()->where('name', $name)->first();

        if ($category !== null) {
            return $category;
        }

        $category = new Category;
        $category->fill(['name' => $name, 'vat_rate_bp' => $vatRateBp, 'is_active' => true]);
        $category->slug = str($name)->slug()->toString();

        $parent === null ? $category->save() : $category->appendToNode($parent)->save();

        return $category;
    }

    protected function discounts(): void
    {
        Coupon::query()->firstOrCreate(['code' => 'DEMO10'], [
            'type' => 'percent',
            'value' => 1000,
            'max_discount' => 100_000,
            'is_active' => true,
        ]);

        Coupon::query()->firstOrCreate(['code' => 'FLAT100'], [
            'type' => 'fixed',
            'value' => 10_000,
            'min_purchase' => 100_000,
            'is_active' => true,
        ]);
    }

    protected function frontPage(): void
    {
        if (HomeSection::query()->count() > 0) {
            return;
        }

        foreach ([
            [HomeSectionType::Categories, 'Shop by category', 0],
            [HomeSectionType::Featured, 'Featured products', 1],
            [HomeSectionType::BestSellers, 'Best sellers', 2],
            [HomeSectionType::NewArrivals, 'New arrivals', 3],
        ] as [$type, $title, $position]) {
            $section = new HomeSection;
            $section->forceFill([
                'type' => $type,
                'title' => $title,
                'position' => $position,
                'is_active' => true,
                'settings' => ['limit' => 8],
            ])->save();
        }
    }

    protected function pages(): void
    {
        foreach ([
            ['about-us', 'About us', '<p>A demonstration shop, selling safety equipment and fasteners.</p>'],
            ['delivery', 'Delivery', '<p>Inside Dhaka: 1-2 days. Elsewhere in Bangladesh: 3-5 days.</p>'],
            ['returns', 'Returns', '<p>Unused goods may be returned within seven days.</p>'],
        ] as [$slug, $title, $content]) {
            Page::query()->firstOrCreate(['slug' => $slug], [
                'title' => $title,
                'content' => $content,
                'is_active' => true,
            ]);
        }
    }

    /**
     * A customer who is already verified, so the API can be tried without
     * digging a one-time code out of the log.
     */
    protected function customer(): User
    {
        $customer = User::query()->where('email', 'customer@example.com')->first();

        if ($customer === null) {
            $customer = User::create([
                'name' => 'Rafi Ahmed',
                'email' => 'customer@example.com',
                'password' => self::PASSWORD,
            ]);

            $customer->forceFill([
                'phone' => '+8801712345678',
                'email_verified_at' => now(),
                'phone_verified_at' => now(),
            ])->save();

            $customer->assignRole(RoleName::Customer->value);
        }

        if ($customer->addresses()->count() === 0) {
            $district = Location::query()->where('level', 'district')->where('name', 'Dhaka')->first();

            $customer->addresses()->create([
                'label' => 'Home',
                'name' => 'Rafi Ahmed',
                'phone' => '+8801712345678',
                'division_id' => $district?->parent_id,
                'district_id' => $district?->id,
                'area' => 'Dhanmondi',
                'line1' => 'House 12, Road 4',
                'postcode' => '1209',
                'is_default_shipping' => true,
                'is_default_billing' => true,
            ]);
        }

        return $customer;
    }
}
