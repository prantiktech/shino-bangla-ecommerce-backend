<?php

namespace Tests\Feature\Shop;

use App\Enums\BusinessApplicationStatus;
use App\Enums\PermissionName;
use App\Models\BusinessApplication;
use App\Models\BusinessApplicationDocument;
use App\Models\Location;
use App\Models\User;
use App\Notifications\NewBusinessApplicationAlert;
use Database\Seeders\BangladeshLocationSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Tests\ApiTestCase;

/**
 * The wholesale application form: anybody may send one, its identity
 * documents never reach a public link, and staff work through the list.
 */
class BusinessApplicationTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(BangladeshLocationSeeder::class);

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
            'business_name' => 'Rahman Safety Traders',
            'business_type' => 'proprietorship',
            'trade_license_number' => 'TRAD/DNCC/012345/2026',
            'bin_tin' => '000123456-0101',
            'business_address' => 'Shop 14, Nawabpur Road',
            'district_id' => Location::query()->where('level', 'district')->where('name', 'Dhaka')->value('id'),
            'interested_in' => 'Fire extinguishers, about 50 a month',
            'contact_name' => 'Abdur Rahman',
            'designation' => 'Proprietor',
            'phone' => '01712 345678',
            'email' => 'rahman@example.com',
            'trade_license' => [UploadedFile::fake()->create('license-page-1.pdf', 300, 'application/pdf'), UploadedFile::fake()->image('license-page-2.jpg')],
            'nid_front' => UploadedFile::fake()->image('nid-front.jpg'),
            'nid_back' => UploadedFile::fake()->image('nid-back.png'),
        ];
    }

    protected function staff(PermissionName ...$permissions): string
    {
        return $this->tokenFor(User::factory()->withPermissions(...$permissions)->create());
    }

    public function test_anybody_can_apply_and_the_documents_stay_private(): void
    {
        $reviewer = User::factory()->withPermissions(PermissionName::BusinessApplicationsView)->create();

        $this->post(route('api.v1.business-applications.store'), $this->form(), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.message', 'Thank you. We have received your application and will be in touch.');

        $application = BusinessApplication::query()->sole();

        $this->assertSame(BusinessApplicationStatus::New, $application->status);
        $this->assertSame('+8801712345678', $application->phone);
        $this->assertNull($application->user_id);

        $documents = $application->documents()->get();
        $this->assertSame(['trade_license', 'trade_license', 'nid_front', 'nid_back'], $documents->map(static fn (BusinessApplicationDocument $document): string => $document->type->value)->all());

        foreach ($documents as $document) {
            Storage::disk('local')->assertExists($document->path);
            $this->assertStringStartsWith("business-applications/{$application->id}/", $document->path);
        }

        $this->assertSame('pdf', pathinfo($documents->firstOrFail()->path, PATHINFO_EXTENSION));
        $this->assertSame([], Storage::disk('public')->allFiles());

        Notification::assertSentTo($reviewer, NewBusinessApplicationAlert::class);
    }

    public function test_a_signed_in_applicant_is_linked_and_one_licence_file_is_enough(): void
    {
        $customer = User::factory()->customer()->create();

        $this->withToken($this->tokenFor($customer))
            ->post(route('api.v1.business-applications.store'), $this->form(['trade_license' => UploadedFile::fake()->image('license.jpg')]), ['Accept' => 'application/json'])
            ->assertCreated();

        $application = BusinessApplication::query()->sole();
        $this->assertSame($customer->id, $application->user_id);
        $this->assertSame(3, $application->documents()->count());
    }

    public function test_missing_or_unsuitable_documents_are_refused(): void
    {
        $headers = ['Accept' => 'application/json'];

        $this->post(route('api.v1.business-applications.store'), $this->form(['nid_back' => null]), $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('nid_back');

        $this->post(route('api.v1.business-applications.store'), $this->form(['nid_front' => UploadedFile::fake()->create('nid.exe', 10, 'application/x-msdownload')]), $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('nid_front');

        $this->post(route('api.v1.business-applications.store'), $this->form(['nid_front' => UploadedFile::fake()->image('huge.jpg')->size(5000)]), $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('nid_front');

        $this->post(route('api.v1.business-applications.store'), $this->form(['trade_license' => [
            UploadedFile::fake()->image('1.jpg'), UploadedFile::fake()->image('2.jpg'),
            UploadedFile::fake()->image('3.jpg'), UploadedFile::fake()->image('4.jpg'),
        ]]), $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('trade_license');

        $this->post(route('api.v1.business-applications.store'), $this->form(['website' => 'http://spam.example']), $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('website');

        $this->assertSame(0, BusinessApplication::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_one_open_application_per_mobile_number(): void
    {
        $headers = ['Accept' => 'application/json'];

        $this->post(route('api.v1.business-applications.store'), $this->form(), $headers)->assertCreated();

        // The same number written another way is the same applicant.
        $this->post(route('api.v1.business-applications.store'), $this->form(['phone' => '+8801712345678']), $headers)
            ->assertStatus(409)
            ->assertJsonPath('code', 'BUSINESS_APPLICATION_EXISTS');

        // Once the first is decided, they may apply again.
        BusinessApplication::query()->sole()->forceFill(['status' => BusinessApplicationStatus::Rejected])->save();

        $this->post(route('api.v1.business-applications.store'), $this->form(), $headers)->assertCreated();
    }

    public function test_staff_see_the_list_and_open_the_documents(): void
    {
        $this->post(route('api.v1.business-applications.store'), $this->form(), ['Accept' => 'application/json'])->assertCreated();
        $application = BusinessApplication::query()->sole();
        $token = $this->staff(PermissionName::BusinessApplicationsView);

        $this->withToken($token)
            ->getJson(route('api.v1.admin.business-applications.index', ['q' => 'Rahman', 'status' => 'new']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.business.name', 'Rahman Safety Traders')
            ->assertJsonPath('data.0.business.district', 'Dhaka')
            ->assertJsonPath('data.0.documents_count', 4)
            ->assertJsonPath('meta.new', 1);

        $detail = $this->withToken($token)
            ->getJson(route('api.v1.admin.business-applications.show', $application))
            ->assertOk()
            ->assertJsonPath('data.contact.phone', '+8801712345678')
            ->assertJsonPath('data.documents.2.type', 'nid_front')
            ->assertJsonMissingPath('data.documents.0.path');

        $url = $detail->json('data.documents.2.url');
        $this->assertIsString($url);

        $this->withToken($token)->get($url)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('Content-Disposition', 'inline; filename=nid-front.jpg');

        $this->assertSame(1, Activity::query()->where('event', 'business_document_viewed')->count());

        // A document is only reachable through its own application.
        $this->post(route('api.v1.business-applications.store'), $this->form(['phone' => '01812345678']), ['Accept' => 'application/json'])->assertCreated();
        $otherDocument = BusinessApplicationDocument::query()->where('business_application_id', '!=', $application->id)->firstOrFail();

        $this->withToken($token)
            ->get(route('api.v1.admin.business-applications.documents.show', [$application->id, $otherDocument->id]))
            ->assertNotFound();
    }

    public function test_staff_record_progress_and_deleting_erases_the_documents(): void
    {
        $this->post(route('api.v1.business-applications.store'), $this->form(), ['Accept' => 'application/json'])->assertCreated();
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
        $this->post(route('api.v1.business-applications.store'), $this->form(), ['Accept' => 'application/json'])->assertCreated();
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
