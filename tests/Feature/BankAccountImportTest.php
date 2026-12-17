<?php

namespace Tests\Feature;

use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\BankBranch;
use App\Models\Employee;
use App\Models\Scheme;
use App\Models\User;
use App\Services\BankAccountImportService;
use App\Support\Xlsx\XlsxWriter;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Needs MySQL/MariaDB, like SchemeScopeTest: php artisan test --filter=BankAccountImportTest */
class BankAccountImportTest extends TestCase
{
    use RefreshDatabase;

    private Scheme $scheme;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AccessControlSeeder::class);

        $this->scheme = Scheme::create(['name' => 'General', 'mihcm_name' => 'General', 'source' => 'mihcm']);
        foreach (['001' => 'Amal', '002' => 'Bimal'] as $no => $name) {
            Employee::create(['employee_no' => (string) $no, 'full_name' => $name, 'scheme_id' => $this->scheme->id, 'is_active' => true]);
        }
        $bank = Bank::create(['code' => '7010', 'name' => 'Test Bank']);
        BankBranch::create(['bank_id' => $bank->id, 'code' => '005', 'name' => 'Main']);
        $this->user = User::factory()->create(['username' => 'importer', 'password_changed_at' => now()]);
    }

    /** @param array<int, array<int, string>> $rows */
    private function stage(array $rows)
    {
        $header = array_column(array_values(BankAccountImportService::COLUMNS), 0);
        $path = tempnam(sys_get_temp_dir(), 't');
        file_put_contents($path, (new XlsxWriter)->addSheet('Bank accounts', [$header, ...$rows])->toBinary());

        return app(BankAccountImportService::class)->stage($this->scheme, $path, 'test.xlsx', $this->user);
    }

    public function test_rows_are_checked_and_valid_ones_added(): void
    {
        $batch = $this->stage([
            ['001', 'Amal', '7010', '005', '111111111', 'A'],   // valid
            ['001', 'Amal', '7010', '5', '222222222', 'A'],     // valid (leading zeros dropped by Excel)
            ['001', 'Amal', '7010', '005', '333333333', 'A'],   // third account
            ['002', 'Bimal', '7010', '005', '111111111', 'B'],  // same number as row 2
            ['002', 'Bimal', '9999', '005', '444444444', 'B'],  // unknown bank
            ['002', 'Bimal', '7010', '999', '444444444', 'B'],  // unknown branch
            ['002', 'Bimal', '', '', '', ''],                   // skipped
        ]);

        $this->assertSame([2, 4, 1], [$batch->valid_rows, $batch->error_rows, $batch->skipped_rows]);
        $this->assertSame(0, BankAccount::count());

        $this->assertSame(2, app(BankAccountImportService::class)->apply($batch, $this->user));
        $this->assertSame(2, BankAccount::count());
        $this->assertSame(1, BankAccount::where('is_active', true)->count());
        $this->assertNull($batch->rows()->first()->data['account_number']);
    }

    public function test_rules_are_checked_again_when_confirming(): void
    {
        $first = $this->stage([['001', 'Amal', '7010', '005', '555555555', 'A']]);
        $second = $this->stage([['002', 'Bimal', '7010', '005', '555555555', 'B']]);

        app(BankAccountImportService::class)->apply($first, $this->user);

        $this->assertSame(0, app(BankAccountImportService::class)->apply($second, $this->user));
        $this->assertSame('error', $second->rows()->first()->status);
    }
}
