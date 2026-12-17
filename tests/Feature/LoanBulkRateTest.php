<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Loan;
use App\Models\LoanRateChange;
use App\Models\LoanType;
use App\Models\Scheme;
use App\Models\User;
use App\Services\LoanBulkRateService;
use App\Services\LoanService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Needs MySQL/MariaDB, like SchemeScopeTest: php artisan test --filter=LoanBulkRateTest */
class LoanBulkRateTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_selected_loans_of_the_scheme_and_type_change(): void
    {
        $user = User::factory()->create(['username' => 'rates', 'password_changed_at' => now()]);
        $general = Scheme::create(['name' => 'General', 'mihcm_name' => 'General', 'source' => 'mihcm']);
        $other = Scheme::create(['name' => 'Officer', 'mihcm_name' => 'Officer', 'source' => 'mihcm']);
        $type = LoanType::create(['code' => 'STAFF', 'name' => 'Staff loan', 'interest_method' => 'declining', 'default_rate' => 10, 'settlement_interest_rule' => 'none', 'is_active' => true]);

        $loan = function (string $no, Scheme $scheme) use ($type, $user): Loan {
            $employee = Employee::create(['employee_no' => $no, 'full_name' => $no, 'scheme_id' => $scheme->id, 'is_active' => true]);

            return app(LoanService::class)->create($employee, $type, ['amount' => '12000', 'term' => 12, 'disbursed_on' => '2027-01-01', 'first_due_month' => '2027-02-01'], $user);
        };
        $selected = $loan('E1', $general);
        $unticked = $loan('E2', $general);
        $otherScheme = $loan('E3', $other);

        $run = fn () => app(LoanBulkRateService::class)->apply($general->id, $type->id, [$selected->id, $otherScheme->id], Carbon::parse('2027-02-01'), '12', 'Policy', $user);
        $result = $run();

        $this->assertSame(1, $result['changed']);
        $this->assertCount(1, $result['skipped']); // the other scheme's loan
        $this->assertEquals(12, $selected->fresh()->current_rate);
        $this->assertEquals(10, $unticked->fresh()->current_rate);
        $this->assertEquals(10, $otherScheme->fresh()->current_rate);
        $this->assertSame(1, LoanRateChange::count());

        $this->assertSame(0, $run()['changed']); // already at the new rate
        $this->assertSame(1, LoanRateChange::count());
    }
}
