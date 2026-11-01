<?php

namespace Tests\Feature\Admin;

use App\Enums\ActivityLogName;
use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;
use Tests\ApiTestCase;

/**
 * The staff screen opens one colleague's activity: everything they did, and
 * nothing anybody else did.
 */
class StaffActivityLogTest extends ApiTestCase
{
    protected User $admin;

    protected string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->withRole(RoleName::SuperAdmin)->create(['name' => 'Owner']);
        $this->token = $this->tokenFor($this->admin);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return TestResponse<JsonResponse>
     */
    protected function activityOf(User $staff, array $query = []): TestResponse
    {
        return $this->withToken($this->token)
            ->getJson(route('api.v1.staff.activity-log', ['staff' => $staff->id] + $query));
    }

    protected function colleague(string $name = 'Rahim'): User
    {
        return User::factory()->create(['name' => $name])
            ->assignRole($this->staffRole('Order desk', PermissionName::OrdersView, PermissionName::CustomersUpdate));
    }

    protected function record(User $causer, string $event, ActivityLogName $log = ActivityLogName::Admin): void
    {
        app(AuditLogger::class)->record($log, $event, "{$causer->name}: {$event}", causer: $causer);
    }

    public function test_it_lists_what_one_member_of_staff_did_newest_first(): void
    {
        $rahim = $this->colleague();
        $karim = $this->colleague('Karim');

        $this->record($rahim, 'order_status_changed');
        $this->record($karim, 'product_updated');
        $this->record($rahim, 'access_denied', ActivityLogName::Security);

        $this->activityOf($rahim)
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.event', 'access_denied')
            ->assertJsonPath('data.0.log', 'security')
            ->assertJsonPath('data.1.event', 'order_status_changed')
            ->assertJsonPath('data.1.causer', ['id' => $rahim->id, 'name' => 'Rahim'])
            ->assertJsonPath('meta.staff', ['id' => $rahim->id, 'name' => 'Rahim'])
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.events', ['access_denied', 'order_status_changed']);
    }

    public function test_a_change_made_through_the_back_office_shows_up_under_whoever_made_it(): void
    {
        $rahim = $this->colleague();
        $customer = User::factory()->withRole(RoleName::Customer)->create(['name' => 'Shopper']);

        $this->asFreshRequest()
            ->withToken($this->tokenFor($rahim))
            ->putJson(route('api.v1.admin.customers.update', ['customer' => $customer->id]), ['is_active' => false])
            ->assertOk();

        $this->asFreshRequest()
            ->activityOf($rahim)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.event', 'customer_updated')
            ->assertJsonPath('data.0.description', 'Deactivated customer Shopper')
            ->assertJsonPath('data.0.subject', ['type' => 'user', 'id' => $customer->id]);
    }

    public function test_it_pages_like_every_other_list(): void
    {
        $rahim = $this->colleague();

        foreach (range(1, 3) as $i) {
            $this->record($rahim, "event_{$i}");
        }

        $this->activityOf($rahim, ['per_page' => 2, 'page' => 2])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.event', 'event_1')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonStructure(['links' => ['first', 'last', 'prev', 'next']]);
    }

    public function test_it_takes_the_logs_filters(): void
    {
        $rahim = $this->colleague();

        $this->record($rahim, 'order_status_changed');
        $this->record($rahim, 'product_updated');
        $this->record($rahim, 'access_denied', ActivityLogName::Security);

        $this->activityOf($rahim, ['event' => 'product_updated'])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.event', 'product_updated');

        $this->activityOf($rahim, ['log' => 'admin'])
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->activityOf($rahim, ['q' => 'order'])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.event', 'order_status_changed');
    }

    public function test_a_shopper_a_deleted_colleague_and_an_unknown_id_are_not_found(): void
    {
        $customer = User::factory()->withRole(RoleName::Customer)->create();
        $this->record($customer, 'profile_updated', ActivityLogName::Account);

        $this->activityOf($customer)->assertNotFound();

        $gone = $this->colleague('Gone');
        $gone->delete();

        $this->activityOf($gone)->assertNotFound();

        $this->withToken($this->token)
            ->getJson(route('api.v1.staff.activity-log', ['staff' => 999999]))
            ->assertNotFound();
    }

    public function test_seeing_the_staff_list_is_not_enough_to_read_their_activity(): void
    {
        $rahim = $this->colleague();
        $manager = User::factory()->create()->assignRole($this->staffRole('Manager', PermissionName::StaffView));

        $this->asFreshRequest()
            ->withToken($this->tokenFor($manager))
            ->getJson(route('api.v1.staff.activity-log', ['staff' => $rahim->id]))
            ->assertForbidden();

        $auditor = User::factory()->create()->assignRole($this->staffRole('Auditor', PermissionName::ActivityLogView));

        $this->asFreshRequest()
            ->withToken($this->tokenFor($auditor))
            ->getJson(route('api.v1.staff.activity-log', ['staff' => $rahim->id]))
            ->assertOk();
    }
}
