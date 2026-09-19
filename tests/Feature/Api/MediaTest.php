<?php

namespace Tests\Feature\Api;

use App\Enums\PermissionName;
use App\Models\Media;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Tests\ApiTestCase;

class MediaTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    public function test_an_upload_is_stored_as_resized_webp_copies(): void
    {
        $user = User::factory()->withPermissions(PermissionName::MediaUpload)->create();

        $response = $this->withToken($this->tokenFor($user))
            ->post(route('api.v1.admin.media.store'), [
                'file' => UploadedFile::fake()->image('extinguisher.jpg', 3000, 2000),
                'alt' => '৫ কেজি ফায়ার এক্সটিংগুইশার',
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.mime_type', 'image/webp')
            ->assertJsonPath('data.width', 1600)
            ->assertJsonPath('data.height', 1067)
            ->assertJsonPath('data.alt', '৫ কেজি ফায়ার এক্সটিংগুইশার')
            ->assertJsonPath('data.is_attached', false);

        $this->assertSame(['thumb', 'card', 'full'], array_keys($response->json('data.sizes')));
        $this->assertSame($response->json('data.sizes.full'), $response->json('data.url'));

        $media = Media::query()->sole();
        $files = Storage::disk('public')->files($media->path);

        $this->assertEqualsCanonicalizing(
            ["{$media->path}/thumb.webp", "{$media->path}/card.webp", "{$media->path}/full.webp"],
            $files,
        );

        [$thumbWidth] = getimagesizefromstring((string) Storage::disk('public')->get("{$media->path}/thumb.webp")) ?: [0];
        $this->assertSame(200, $thumbWidth);
    }

    public function test_a_small_image_is_never_scaled_up(): void
    {
        $user = User::factory()->withPermissions(PermissionName::MediaUpload)->create();

        $this->withToken($this->tokenFor($user))
            ->post(route('api.v1.admin.media.store'), [
                'file' => UploadedFile::fake()->image('bolt.png', 150, 100),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.width', 150)
            ->assertJsonPath('data.height', 100);
    }

    public function test_the_upload_is_recorded_in_the_activity_log(): void
    {
        $user = User::factory()->withPermissions(PermissionName::MediaUpload)->create();

        $this->withToken($this->tokenFor($user))
            ->post(route('api.v1.admin.media.store'), [
                'file' => UploadedFile::fake()->image('a.jpg', 800, 800),
            ], ['Accept' => 'application/json'])
            ->assertCreated();

        $activity = Activity::query()->sole();

        $this->assertSame('created', $activity->event);
        $this->assertTrue($activity->subject?->is(Media::query()->sole()));
        $this->assertTrue($activity->causer?->is($user));
    }

    public function test_uploading_requires_the_permission(): void
    {
        $user = User::factory()->withPermissions(PermissionName::ProductsView)->create();

        $this->withToken($this->tokenFor($user))
            ->post(route('api.v1.admin.media.store'), [
                'file' => UploadedFile::fake()->image('a.jpg'),
            ], ['Accept' => 'application/json'])
            ->assertForbidden();

        $this->assertSame(0, Media::query()->count());
    }

    public function test_svg_gif_and_non_image_files_are_refused(): void
    {
        $user = User::factory()->withPermissions(PermissionName::MediaUpload)->create();
        $token = $this->tokenFor($user);

        $files = [
            UploadedFile::fake()->createWithContent('a.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'),
            UploadedFile::fake()->image('a.gif'),
            UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'),
            UploadedFile::fake()->createWithContent('a.jpg', 'this is not an image'),
        ];

        foreach ($files as $file) {
            $this->withToken($token)
                ->post(route('api.v1.admin.media.store'), ['file' => $file], ['Accept' => 'application/json'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['file']);
        }

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_oversized_uploads_are_refused(): void
    {
        config(['media.max_dimension' => 1000, 'media.max_upload_kb' => 50]);
        $user = User::factory()->withPermissions(PermissionName::MediaUpload)->create();
        $token = $this->tokenFor($user);

        $this->withToken($token)
            ->post(route('api.v1.admin.media.store'), [
                'file' => UploadedFile::fake()->image('huge.jpg', 1200, 800),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file']);

        $this->withToken($token)
            ->post(route('api.v1.admin.media.store'), [
                'file' => UploadedFile::fake()->image('heavy.jpg', 500, 500)->size(60),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file']);
    }

    public function test_deleting_an_image_hides_it_but_keeps_the_record_and_files(): void
    {
        $uploader = User::factory()->withPermissions(PermissionName::MediaUpload, PermissionName::MediaDelete)->create();
        $token = $this->tokenFor($uploader);

        $id = $this->withToken($token)
            ->post(route('api.v1.admin.media.store'), [
                'file' => UploadedFile::fake()->image('a.jpg', 800, 600),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data.id');

        $this->withToken($token)
            ->deleteJson(route('api.v1.admin.media.destroy', $id))
            ->assertNoContent();

        $this->assertSame(0, Media::query()->count());
        $this->assertSoftDeleted('media', ['id' => $id]);
        $this->assertCount(3, Storage::disk('public')->allFiles());

        // Gone as far as the API is concerned.
        $this->withToken($token)
            ->deleteJson(route('api.v1.admin.media.destroy', $id))
            ->assertNotFound();
    }

    public function test_deleting_requires_the_permission(): void
    {
        $media = Media::factory()->create();
        $user = User::factory()->withPermissions(PermissionName::MediaUpload)->create();

        $this->withToken($this->tokenFor($user))
            ->deleteJson(route('api.v1.admin.media.destroy', $media))
            ->assertForbidden();

        $this->assertModelExists($media);
    }

    public function test_the_prune_command_removes_only_old_unattached_uploads(): void
    {
        $abandoned = Media::factory()->create(['created_at' => now()->subHours(25)]);
        $recent = Media::factory()->create(['created_at' => now()->subHours(2)]);
        $attached = Media::factory()->create([
            'created_at' => now()->subDays(30),
            'model_type' => 'product',
            'model_id' => 1,
        ]);

        Storage::disk('public')->put("{$abandoned->path}/full.webp", 'x');

        $this->assertSame(0, Artisan::call('media:prune-unattached'));

        $this->assertModelMissing($abandoned);
        $this->assertModelExists($recent);
        $this->assertModelExists($attached);
        $this->assertFalse(Storage::disk('public')->exists("{$abandoned->path}/full.webp"));
    }
}
