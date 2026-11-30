<?php

namespace Tests\Feature\Shop;

use App\Enums\BusinessApplicationStatus;
use App\Enums\BusinessDocumentType;
use App\Enums\BusinessType;
use App\Enums\PermissionName;
use App\Models\Brand;
use App\Models\BusinessApplication;
use App\Models\BusinessApplicationDocument;
use App\Models\Location;
use App\Models\Product;
use App\Models\User;
use App\Notifications\NewBusinessApplicationAlert;
use Database\Seeders\BangladeshLocationSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Tests\ApiTestCase;

/**
 * The B2B request (quotation) form: anybody may send one, its files never
 * reach a public link, and staff work through the list. Applications from the
 * old wholesale form keep showing what they had.
 */
class BusinessApplicationTest extends ApiTestCase
{
    protected const array JSON = ['Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        Notification::fake();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function form(array $overrides = []): array
    {
        return $overrides + [
            'contact_name' => 'Abdur Rahman',
            'business_name' => 'Rahman Safety Traders',
            'email' => 'rahman@example.com',
            'phone' => '01712 345678',
            'interested_in' => '50 x 5 kg ABC fire extinguishers, delivered to Gazipur',
            'message' => 'Needed before the end of December.',
            'attachments' => [
                UploadedFile::fake()->create('item-list.pdf', 300, 'application/pdf'),
                UploadedFile::fake()->image('site-photo.jpg'),
            ],
        ];
    }

    protected function staff(PermissionName ...$permissions): string
    {
        return $this->tokenFor(User::factory()->withPermissions(...$permissions)->create());
    }

    public function test_anybody_can_ask_for_a_quotation_and_the_files_stay_private(): void
    {
        $reviewer = User::factory()->withPermissions(PermissionName::BusinessApplicationsView)->create();

        $this->post(route('api.v1.business-applications.store'), $this->form(), self::JSON)
            ->assertCreated()
            ->assertJsonPath('data.message', 'Thank you. We have received your request and will be in touch.');

        $application = BusinessApplication::query()->sole();

        $this->assertSame(BusinessApplicationStatus::New, $application->status);
        $this->assertSame('Abdur Rahman', $application->contact_name);
        $this->assertSame('Rahman Safety Traders', $application->business_name);
        $this->assertSame('+8801712345678', $application->phone);
        $this->assertNull($application->brand_id);
        $this->assertNull($application->business_type);
        $this->assertNull($application->user_id);

        $documents = $application->documents()->get();
        $this->assertSame(['attachment', 'attachment'], $documents->map(static fn (BusinessApplicationDocument $document): string => $document->type->value)->all());

        foreach ($documents as $document) {
            Storage::disk('local')->assertExists($document->path);
            $this->assertStringStartsWith("business-applications/{$application->id}/", $document->path);
        }

        $this->assertSame('pdf', pathinfo($documents->firstOrFail()->path, PATHINFO_EXTENSION));
        $this->assertSame([], Storage::disk('public')->allFiles());

        Notification::assertSentTo($reviewer, NewBusinessApplicationAlert::class, function (NewBusinessApplicationAlert $alert) use ($reviewer): bool {
            $mail = $alert->toMail($reviewer);

            return $mail->subject === 'New B2B request: Rahman Safety Traders'
                && in_array('Abdur Rahman (Rahman Safety Traders) has asked for a quotation.', $mail->introLines, true);
        });
    }

    public function test_only_name_phone_and_products_are_needed(): void
    {
        $customer = User::factory()->customer()->create();

        $this->withToken($this->tokenFor($customer))
            ->post(route('api.v1.business-applications.store'), [
                'contact_name' => 'Nusrat Jahan',
                'phone' => '01812345678',
                'interested_in' => 'Galvanised nuts and washers, M10, 2,000 pcs',
            ], self::JSON)
            ->assertCreated();

        $application = BusinessApplication::query()->sole();
        $this->assertSame($customer->id, $application->user_id);
        $this->assertNull($application->business_name);
        $this->assertNull($application->email);
        $this->assertSame(0, $application->documents()->count());

        // A request without a company still makes a readable alert.
        $alert = new NewBusinessApplicationAlert($application);
        $this->assertSame('New B2B request: Nusrat Jahan', $alert->toMail($customer)->subject);
    }

    public function test_a_preferred_brand_and_up_to_five_files_of_any_allowed_kind(): void
    {
        $brand = Brand::factory()->create(['name' => 'Ceasefire', 'is_active' => true]);

        $this->post(route('api.v1.business-applications.store'), $this->form([
            'brand_id' => $brand->id,
            'attachments' => [
                UploadedFile::fake()->create('boq.pdf', 9000, 'application/pdf'),
                UploadedFile::fake()->create('spec.docx', 200, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
                UploadedFile::fake()->create('old-spec.doc', 200, 'application/msword'),
                UploadedFile::fake()->image('photo.png'),
                UploadedFile::fake()->image('photo.webp'),
            ],
        ]), self::JSON)->assertCreated();

        $application = BusinessApplication::query()->sole();
        $this->assertSame($brand->id, $application->brand_id);
        $this->assertSame(5, $application->documents()->count());

        $this->withToken($this->staff(PermissionName::BusinessApplicationsView))
            ->getJson(route('api.v1.admin.business-applications.show', $application))
            ->assertOk()
            ->assertJsonPath('data.business.brand_id', $brand->id)
            ->assertJsonPath('data.business.brand_preference', 'Ceasefire')
            ->assertJsonPath('data.business.interested_in', '50 x 5 kg ABC fire extinguishers, delivered to Gazipur')
            ->assertJsonPath('data.documents.1.label', 'Attachment')
            ->assertJsonPath('data.documents.1.original_name', 'spec.docx');
    }

    public function test_missing_details_and_unsuitable_files_are_refused(): void
    {
        // More attempts than one address may make in an hour.
        config(['security.rate_limits.business_application' => 100]);
        $store = route('api.v1.business-applications.store');

        $this->post($store, $this->form(['contact_name' => '', 'phone' => '', 'interested_in' => '']), self::JSON)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'contact_name' => 'Enter your name.',
                'phone' => 'Enter your mobile number.',
                'interested_in' => 'Pick at least one product or describe what you need.',
            ]);

        $this->post($store, $this->form(['attachments' => [UploadedFile::fake()->create('setup.exe', 10, 'application/x-msdownload')]]), self::JSON)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['attachments.0' => 'Use a PDF, Word (DOC, DOCX) or image (JPG, PNG, WebP) file.']);

        $this->post($store, $this->form(['attachments' => [UploadedFile::fake()->create('huge.pdf', 10241, 'application/pdf')]]), self::JSON)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['attachments.0' => 'Each file must be 10 MB or smaller.']);

        $six = array_map(static fn (int $n): UploadedFile => UploadedFile::fake()->image("{$n}.jpg"), range(1, 6));

        $this->post($store, $this->form(['attachments' => $six]), self::JSON)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['attachments' => 'Attach at most 5 files.']);

        $hidden = Brand::factory()->create(['is_active' => false]);

        $this->post($store, $this->form(['brand_id' => $hidden->id]), self::JSON)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['brand_id' => 'Choose a brand from the list.']);

        $this->post($store, $this->form(['website' => 'http://spam.example']), self::JSON)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('website');

        $this->assertSame(0, BusinessApplication::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_products_picked_from_the_shop_are_enough_and_keep_their_names(): void
    {
        $reviewer = User::factory()->withPermissions(PermissionName::BusinessApplicationsView)->create();
        $blanket = Product::factory()->create(['name' => 'Fire Blanket 1.2 m']);
        $extinguisher = Product::factory()->create(['name' => 'ABC Fire Extinguisher 5 kg']);

        // Picked products only: no written description needed.
        $this->post(route('api.v1.business-applications.store'), [
            'contact_name' => 'Nusrat Jahan',
            'phone' => '01812345678',
            'product_ids' => [$extinguisher->id, $blanket->id],
        ], self::JSON)->assertCreated();

        $application = BusinessApplication::query()->sole();
        $this->assertNull($application->interested_in);
        $this->assertSame(['ABC Fire Extinguisher 5 kg', 'Fire Blanket 1.2 m'], $application->products()->pluck('product_name')->all());

        Notification::assertSentTo($reviewer, NewBusinessApplicationAlert::class, static fn (NewBusinessApplicationAlert $alert): bool => in_array(
            'Products: ABC Fire Extinguisher 5 kg, Fire Blanket 1.2 m',
            $alert->toMail($reviewer)->introLines,
            true,
        ));

        // Renamed and deleted later: the request still says what was asked for.
        $extinguisher->forceFill(['name' => 'ABC Extinguisher (new name)'])->save();
        $blanket->delete();

        $token = $this->staff(PermissionName::BusinessApplicationsView);

        $this->withToken($token)
            ->getJson(route('api.v1.admin.business-applications.show', $application))
            ->assertOk()
            ->assertJsonPath('data.products.0.id', $extinguisher->id)
            ->assertJsonPath('data.products.0.name', 'ABC Fire Extinguisher 5 kg')
            ->assertJsonPath('data.products.0.slug', $extinguisher->slug)
            ->assertJsonPath('data.products.1.name', 'Fire Blanket 1.2 m')
            ->assertJsonPath('data.products.1.slug', null);

        $this->withToken($token)
            ->getJson(route('api.v1.admin.business-applications.index'))
            ->assertJsonPath('data.0.products_count', 2);
    }

    public function test_only_products_the_shop_shows_can_be_picked(): void
    {
        config(['security.rate_limits.business_application' => 100]);
        $store = route('api.v1.business-applications.store');
        $shown = Product::factory()->create();

        foreach ([Product::factory()->draft()->create(), Product::factory()->hidden()->create()] as $unavailable) {
            $this->post($store, $this->form(['product_ids' => [$shown->id, $unavailable->id]]), self::JSON)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['product_ids' => 'One of the products is no longer available. Please remove it and try again.']);
        }

        $this->post($store, $this->form(['product_ids' => [$shown->id, $shown->id]]), self::JSON)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['product_ids.1' => 'A product is picked more than once.']);

        $this->post($store, $this->form(['product_ids' => range(1, 21)]), self::JSON)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['product_ids' => 'Pick at most 20 products.']);

        $this->assertSame(0, BusinessApplication::query()->count());
    }

    public function test_one_open_request_per_mobile_number(): void
    {
        $this->post(route('api.v1.business-applications.store'), $this->form(), self::JSON)->assertCreated();

        // The same number written another way is the same buyer.
        $this->post(route('api.v1.business-applications.store'), $this->form(['phone' => '+8801712345678']), self::JSON)
            ->assertStatus(409)
            ->assertJsonPath('code', 'BUSINESS_APPLICATION_EXISTS');

        // Once the first is decided, they may ask again.
        BusinessApplication::query()->sole()->forceFill(['status' => BusinessApplicationStatus::Rejected])->save();

        $this->post(route('api.v1.business-applications.store'), $this->form(), self::JSON)->assertCreated();
    }

    public function test_staff_see_the_list_and_open_the_files(): void
    {
        $this->post(route('api.v1.business-applications.store'), $this->form(), self::JSON)->assertCreated();
        $application = BusinessApplication::query()->sole();
        $token = $this->staff(PermissionName::BusinessApplicationsView);

        $this->withToken($token)
            ->getJson(route('api.v1.admin.business-applications.index', ['q' => 'rahman@example', 'status' => 'new']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.business.name', 'Rahman Safety Traders')
            ->assertJsonPath('data.0.business.brand_preference', null)
            ->assertJsonPath('data.0.documents_count', 2)
            ->assertJsonPath('meta.new', 1);

        $detail = $this->withToken($token)
            ->getJson(route('api.v1.admin.business-applications.show', $application))
            ->assertOk()
            ->assertJsonPath('data.contact.phone', '+8801712345678')
            ->assertJsonPath('data.business.type', null)
            ->assertJsonPath('data.business.type_label', null)
            ->assertJsonPath('data.documents.1.type', 'attachment')
            ->assertJsonMissingPath('data.documents.0.path');

        $url = $detail->json('data.documents.1.url');
        $this->assertIsString($url);

        $this->withToken($token)->get($url)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('Content-Disposition', 'inline; filename=site-photo.jpg');

        $this->assertSame(1, Activity::query()->where('event', 'business_document_viewed')->count());

        // A file is only reachable through its own request.
        $this->post(route('api.v1.business-applications.store'), $this->form(['phone' => '01812345678']), self::JSON)->assertCreated();
        $otherDocument = BusinessApplicationDocument::query()->where('business_application_id', '!=', $application->id)->firstOrFail();

        $this->withToken($token)
            ->get(route('api.v1.admin.business-applications.documents.show', [$application->id, $otherDocument->id]))
            ->assertNotFound();
    }

    public function test_an_application_from_the_old_wholesale_form_still_shows_everything(): void
    {
        $this->seed(BangladeshLocationSeeder::class);

        $application = new BusinessApplication;
        $application->forceFill([
            'business_name' => 'Old Traders',
            'business_type' => BusinessType::Proprietorship,
            'trade_license_number' => 'TRAD/DNCC/012345/2026',
            'bin_tin' => '000123456-0101',
            'business_address' => 'Shop 14, Nawabpur Road',
            'district_id' => Location::query()->where('level', 'district')->where('name', 'Dhaka')->value('id'),
            'contact_name' => 'Karim',
            'phone' => '+8801912345678',
        ])->save();

        $document = new BusinessApplicationDocument;
        $document->forceFill([
            'business_application_id' => $application->id,
            'type' => BusinessDocumentType::NidFront,
            'path' => 'business-applications/'.$application->id.'/nid.jpg',
            'original_name' => 'nid.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => 1000,
        ])->save();

        $this->withToken($this->staff(PermissionName::BusinessApplicationsView))
            ->getJson(route('api.v1.admin.business-applications.show', $application))
            ->assertOk()
            ->assertJsonPath('data.business.type_label', 'Sole proprietorship')
            ->assertJsonPath('data.business.trade_license_number', 'TRAD/DNCC/012345/2026')
            ->assertJsonPath('data.business.district', 'Dhaka')
            ->assertJsonPath('data.documents.0.label', 'NID (front)');
    }

    public function test_staff_record_progress_and_deleting_erases_the_files(): void
    {
        $this->post(route('api.v1.business-applications.store'), $this->form(), self::JSON)->assertCreated();
        $application = BusinessApplication::query()->sole();
        $paths = $application->documents()->pluck('path')->all();

        $token = $this->staff(PermissionName::BusinessApplicationsView, PermissionName::BusinessApplicationsUpdate, PermissionName::BusinessApplicationsDelete);

        $this->withToken($token)
            ->putJson(route('api.v1.admin.business-applications.update', $application), ['status' => 'contacted', 'admin_note' => 'Called, sending a price list'])
            ->assertOk()
            ->assertJsonPath('data.status', 'contacted')
            ->assertJsonPath('data.admin_note', 'Called, sending a price list');

        $activity = Activity::query()->where('event', 'business_application_updated')->sole();
        $this->assertSame(['status' => 'new', 'admin_note' => null], $activity->attribute_changes?->get('old'));

        $this->withToken($token)
            ->deleteJson(route('api.v1.admin.business-applications.destroy', $application))
            ->assertNoContent();

        $this->assertSoftDeleted($application);
        $this->assertSame(0, BusinessApplicationDocument::query()->count());

        foreach ($paths as $path) {
            Storage::disk('local')->assertMissing($path);
        }
    }

    public function test_each_action_needs_its_permission(): void
    {
        $this->post(route('api.v1.business-applications.store'), $this->form(), self::JSON)->assertCreated();
        $application = BusinessApplication::query()->sole();
        $document = $application->documents()->firstOrFail();

        $viewer = $this->staff(PermissionName::BusinessApplicationsView);

        $this->withToken($viewer)->putJson(route('api.v1.admin.business-applications.update', $application), ['status' => 'approved'])->assertForbidden();
        $this->withToken($viewer)->deleteJson(route('api.v1.admin.business-applications.destroy', $application))->assertForbidden();

        $customer = $this->tokenFor(User::factory()->customer()->create());

        $this->asFreshRequest()->withToken($customer)->getJson(route('api.v1.admin.business-applications.index'))->assertForbidden();
        $this->withToken($customer)->get(route('api.v1.admin.business-applications.documents.show', [$application->id, $document->id]))->assertForbidden();

        $this->asFreshRequest()->withoutToken()
            ->getJson(route('api.v1.admin.business-applications.documents.show', [$application->id, $document->id]))
            ->assertUnauthorized();
    }
}
