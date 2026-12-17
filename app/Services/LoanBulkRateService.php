<?php

namespace App\Services;

use App\Models\Loan;
use App\Models\User;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Interest-rate change for many loans of one scheme and loan type. The rules and the re-pricing are LoanService's:
 * this only chooses the loans and calls it once for each.
 */
class LoanBulkRateService
{
    public function __construct(private LoanService $loans) {}

    /** Active loans of one type whose employee is in the scheme. Loan's own scope keeps out other users' schemes. */
    public function candidates(int $schemeId, int $typeId): Collection
    {
        return Loan::with('employee')->where('status', 'active')->where('loan_type_id', $typeId)
            ->whereHas('employee', fn ($e) => $e->where('scheme_id', $schemeId))
            ->get()
            ->sortBy(fn ($l) => $l->employee->employee_no.' '.$l->reference, SORT_NATURAL)
            ->values();
    }

    /**
     * What the change would do to each loan (nothing saved).
     *
     * @return Collection<int, array{loan: Loan, plan: ?array, error: ?string}>
     */
    public function preview(Collection $loans, Carbon $month, string $rate): Collection
    {
        return $loans->map(function (Loan $loan) use ($month, $rate) {
            try {
                return ['loan' => $loan, 'plan' => $this->loans->rateChangePlan($loan, $month, $rate), 'error' => null];
            } catch (ValidationException $e) {
                return ['loan' => $loan, 'plan' => null, 'error' => (string) collect($e->errors())->flatten()->first()];
            }
        });
    }

    /**
     * Changes the chosen loans. Each is saved on its own, so one that cannot be changed does not stop the others.
     * Running it again is safe: a loan already at the new rate is refused.
     *
     * @param  int[]  $loanIds
     * @return array{changed: int, skipped: string[]}
     */
    public function apply(int $schemeId, int $typeId, array $loanIds, Carbon $month, string $rate, string $reason, User $by): array
    {
        $loanIds = array_values(array_unique($loanIds));
        // only loans that are (still) in this scheme and type, whatever ids were posted
        $loans = $this->candidates($schemeId, $typeId)->whereIn('id', $loanIds);

        $changed = 0;
        $skipped = [];
        foreach ($loans as $loan) {
            try {
                $this->loans->changeRate($loan, $month, $rate, $reason, $by);
                $changed++;
            } catch (ValidationException $e) {
                $skipped[] = $loan->reference.' ('.$loan->employee->employee_no.'): '.collect($e->errors())->flatten()->first();
            }
        }
        if ($gone = count($loanIds) - $loans->count()) {
            $skipped[] = "{$gone} selected loan(s) are no longer active in this scheme and loan type.";
        }

        Audit::log('loan.rate_changed_bulk', null, "Bulk interest rate change to {$rate}% from {$month->format('M Y')}: {$changed} loans changed", context: [
            'scheme_id' => $schemeId, 'loan_type_id' => $typeId, 'rate' => $rate, 'effective_month' => $month->format('Y-m'),
            'reason' => $reason, 'selected' => count($loanIds), 'changed' => $changed,
        ]);

        return ['changed' => $changed, 'skipped' => $skipped];
    }
}
