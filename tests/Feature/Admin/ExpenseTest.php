<?php

namespace Tests\Feature\Admin;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\User;
use Illuminate\Support\Carbon;
use Tests\ApiTestCase;

/**
 * Entering what the shop spends, so the accounting page can show net
 * profit, and keeping the list of what it is spent on.
 */
class ExpenseTest extends ApiTestCase
{
    protected User $owner;

    protected string $token;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-01 10:00:00');

        $this->owner = User::factory()->withRole(RoleName::SuperAdmin)->create(['name' => 'Owner']);
        $this->token = $this->tokenFor($this->owner);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function category(string $name = 'Rent'): ExpenseCategory
    {
        return ExpenseCategory::query()->where('name', $name)->sole();
    }

    public function test_the_shop_starts_with_a_few_categories(): void
    {
        $this->withToken($this->token)
            ->getJson(route('api.v1.admin.accounting.expense-categories.index'))
            ->assertOk()
            ->assertJsonPath('meta.total', 7)
            ->assertJsonPath('data.0.name', 'Marketing')
            ->assertJsonPath('data.0.expenses_count', 0)
            ->assertJsonPath('data.0.expenses_total', 0);
    }

    public function test_an_expense_is_entered_and_says_who_entered_it(): void
    {
        $this->withToken($this->token)
            ->postJson(route('api.v1.admin.accounting.expenses.store'), [
                'expense_category_id' => $this->category()->id,
                'amount' => 2_500_000,
                'spent_on' => '2026-10-31',
                'description' => 'Shop rent, November',
                'paid_via' => 'Bank transfer',
                'reference' => 'RENT-11',
            ])
            ->assertCreated()
            ->assertJsonPath('data.amount', 2_500_000)
            ->assertJsonPath('data.spent_on', '2026-10-31')
            ->assertJsonPath('data.category.name', 'Rent')
            ->assertJsonPath('data.recorded_by', ['id' => $this->owner->id, 'name' => 'Owner']);

        $this->withToken($this->token)
            ->getJson(route('api.v1.admin.activity-log.index', ['subject_type' => 'expense']))
            ->assertOk()
            ->assertJsonPath('data.0.event', 'created')
            ->assertJsonPath('data.0.causer.id', $this->owner->id)
            ->assertJsonPath('data.0.changes.new.amount', 2_500_000);
    }

    public function test_an_expense_needs_a_category_an_amount_and_a_day_already_past(): void
    {
        $category = $this->category('Other');
        $category->delete();

        $this->withToken($this->token)
            ->postJson(route('api.v1.admin.accounting.expenses.store'), [
                'expense_category_id' => $category->id,
                'amount' => 0,
                'spent_on' => '2026-11-02',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['expense_category_id', 'amount', 'spent_on', 'description']);

        $this->assertSame(0, Expense::query()->count());
    }

    public function test_an_expense_is_corrected_and_deleted(): void
    {
        $expense = Expense::query()->create([
            'expense_category_id' => $this->category()->id, 'amount' => 100_000, 'spent_on' => '2026-10-01', 'description' => 'Rent',
        ]);

        $this->withToken($this->token)
            ->putJson(route('api.v1.admin.accounting.expenses.update', $expense), [
                'amount' => 120_000,
                'expense_category_id' => $this->category('Utilities')->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.amount', 120_000)
            ->assertJsonPath('data.category.name', 'Utilities')
            ->assertJsonPath('data.description', 'Rent');

        $this->withToken($this->token)
            ->deleteJson(route('api.v1.admin.accounting.expenses.destroy', $expense))
            ->assertNoContent();

        $this->assertSoftDeleted($expense);

        $this->withToken($this->token)
            ->getJson(route('api.v1.admin.accounting.expenses.show', $expense))
            ->assertNotFound();
    }

    public function test_the_list_filters_and_adds_up_what_it_matches(): void
    {
        $rent = $this->category();
        $marketing = $this->category('Marketing');

        foreach ([[$rent, 30_000, '2026-10-01', 'October rent'], [$marketing, 5_000, '2026-10-15', 'Facebook ads'], [$marketing, 7_000, '2026-09-20', 'Leaflets']] as [$category, $amount, $on, $what]) {
            Expense::query()->create(['expense_category_id' => $category->id, 'amount' => $amount, 'spent_on' => $on, 'description' => $what]);
        }

        $list = fn (array $query) => $this->withToken($this->token)
            ->getJson(route('api.v1.admin.accounting.expenses.index', $query))
            ->assertOk();

        $list([])
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.description', 'Facebook ads')
            ->assertJsonPath('meta.total_amount', 42_000);

        $list(['from' => '2026-10-01', 'to' => '2026-10-31'])->assertJsonCount(2, 'data')->assertJsonPath('meta.total_amount', 35_000);
        $list(['category_id' => $marketing->id])->assertJsonCount(2, 'data')->assertJsonPath('meta.total_amount', 12_000);
        $list(['q' => 'facebook'])->assertJsonCount(1, 'data');
        $list(['per_page' => 1, 'page' => 2])->assertJsonCount(1, 'data')->assertJsonPath('meta.total_amount', 42_000);
    }

    public function test_categories_are_added_renamed_and_deleted(): void
    {
        $this->withToken($this->token)
            ->postJson(route('api.v1.admin.accounting.expense-categories.store'), ['name' => 'Rent'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');

        $id = $this->withToken($this->token)
            ->postJson(route('api.v1.admin.accounting.expense-categories.store'), ['name' => ' Internet ', 'description' => 'Broadband'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Internet')
            ->json('data.id');

        $category = ExpenseCategory::query()->whereKey($id)->sole();

        $expense = Expense::query()->create([
            'expense_category_id' => $category->id, 'amount' => 1_500_00, 'spent_on' => '2026-10-05', 'description' => 'October bill',
        ]);

        $this->withToken($this->token)
            ->putJson(route('api.v1.admin.accounting.expense-categories.update', $category), ['name' => 'Internet & phone'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Internet & phone')
            ->assertJsonPath('data.expenses_count', 1)
            ->assertJsonPath('data.expenses_total', 150_000);

        $this->withToken($this->token)
            ->deleteJson(route('api.v1.admin.accounting.expense-categories.destroy', $category))
            ->assertNoContent();

        // Off the list, but the expense keeps it - and the name can be used again.
        $this->withToken($this->token)
            ->getJson(route('api.v1.admin.accounting.expenses.show', $expense))
            ->assertOk()
            ->assertJsonPath('data.category', ['id' => $category->id, 'name' => 'Internet & phone', 'deleted' => true]);

        $this->withToken($this->token)
            ->postJson(route('api.v1.admin.accounting.expense-categories.store'), ['name' => 'Internet & phone'])
            ->assertCreated();
    }

    public function test_reading_and_changing_take_separate_permissions(): void
    {
        $viewer = $this->tokenFor(User::factory()->withPermissions(PermissionName::AccountingView)->create());

        $this->withToken($viewer)->getJson(route('api.v1.admin.accounting.expenses.index'))->assertOk();
        $this->withToken($viewer)
            ->postJson(route('api.v1.admin.accounting.expenses.store'), [
                'expense_category_id' => $this->category()->id, 'amount' => 100, 'spent_on' => '2026-10-01', 'description' => 'Tea',
            ])
            ->assertForbidden();
        $this->withToken($viewer)
            ->postJson(route('api.v1.admin.accounting.expense-categories.store'), ['name' => 'Tea'])
            ->assertForbidden();

        $this->asFreshRequest()
            ->withToken($this->tokenFor(User::factory()->withPermissions(PermissionName::OrdersView)->create()))
            ->getJson(route('api.v1.admin.accounting.expenses.index'))
            ->assertForbidden();

        $this->assertSame(0, Expense::query()->count());
    }
}
