<?php

namespace Tests\Feature\Admin;

use App\Enums\PermissionName;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\ApiTestCase;

class BulkImageUploadTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    protected function uploader(): string
    {
        return $this->tokenFor(User::factory()->withPermissions(
            PermissionName::ProductsUpdate,
            PermissionName::MediaUpload,
        )->create());
    }

    public function test_images_are_matched_to_products_by_the_file_name(): void
    {
        $product = Product::factory()->withVariants(2)->create();
        [$first, $second] = $product->variants()->orderBy('position')->get()->all();

        $response = $this->withToken($this->uploader())
            ->post(route('api.v1.admin.products.images.bulk'), [
                'files' => [
                    UploadedFile::fake()->image("{$first->sku}.jpg", 900, 900),
                    UploadedFile::fake()->image("{$first->sku}_2.jpg", 900, 900),
                    UploadedFile::fake()->image("{$second->sku}.jpg", 900, 900),
                    UploadedFile::fake()->image('NO-SUCH-SKU.jpg', 900, 900),
                    UploadedFile::fake()->image('what is this.jpg', 900, 900),
                ],
            ], ['Accept' => 'application/json'])
            ->assertOk();

        $this->assertSame(
            ['attached', 'attached', 'attached', 'skipped', 'skipped'],
            array_column($response->json('data'), 'status'),
        );

        // The default variant's image is the product's main image.
        $this->assertNotNull($product->mainImage()->first());
        $this->assertCount(1, $product->gallery()->get());
        $this->assertNotNull($second->image()->first());
    }

    public function test_uploading_images_requires_both_permissions(): void
    {
        $product = Product::factory()->create();
        $sku = $product->variants()->value('sku');
        $token = $this->tokenFor(User::factory()->withPermissions(PermissionName::ProductsUpdate)->create());

        $this->withToken($token)
            ->post(route('api.v1.admin.products.images.bulk'), [
                'files' => [UploadedFile::fake()->image("{$sku}.jpg")],
            ], ['Accept' => 'application/json'])
            ->assertForbidden();
    }

    public function test_at_most_twenty_files_per_request(): void
    {
        $files = [];
        for ($i = 0; $i < 21; $i++) {
            $files[] = UploadedFile::fake()->image("SKU-{$i}.jpg");
        }

        $this->withToken($this->uploader())
            ->post(route('api.v1.admin.products.images.bulk'), ['files' => $files], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['files']);
    }
}
