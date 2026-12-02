<?php

namespace Database\Seeders;

use App\Models\PayComponent;
use App\Models\PayComponentGroup;
use App\Services\PayComponentService;
use Illuminate\Database\Seeder;

/** Optional starter set to play with: php artisan db:seed --class=PayComponentSampleSeeder. Edit freely. Statutory (EPF/MSPS/ETF/tax) rates are NOT seeded. */
class PayComponentSampleSeeder extends Seeder
{
    public function run(PayComponentService $service): void
    {
        $base = ['rounding_mode' => 'half_up', 'rounding_dp' => 2, 'proration' => 'none', 'payment_timing' => 'regular', 'pay_cycle_rule' => 'every_period',
            'epf_applicable' => false, 'msps_applicable' => false, 'etf_applicable' => false, 'tax_applicable' => false, 'ot_base' => false,
            'default_amount' => null, 'percentage_rate' => null, 'percentage_of' => null, 'formula' => null,
            'effective_from' => now()->startOfYear()->toDateString(), 'change_note' => 'Sample data'];

        $samples = [
            ['BASIC', 'Basic Salary', 'earning', 10, 'Basic', ['calc_method' => 'fixed', 'proration' => 'calendar_days', 'epf_applicable' => true, 'msps_applicable' => true, 'etf_applicable' => true, 'tax_applicable' => true, 'ot_base' => true]],
        ];

        foreach ($samples as [$code, $name, $type, $order, $group, $v]) {
            if (PayComponent::where('code', $code)->exists()) {
                continue;
            }
            $service->create([
                'code' => $code, 'name' => $name, 'type' => $type, 'show_on_payslip' => true, 'payslip_order' => $order, 'description' => null,
                'pay_component_group_id' => PayComponentGroup::where('name', $group)->value('id'),
            ], $v + $base);
        }
    }
}
