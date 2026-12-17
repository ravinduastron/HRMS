<?php

namespace App\Http\Controllers;

use App\Models\BankAccountImportBatch;
use App\Models\Scheme;
use App\Services\BankAccountImportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** Excel upload of employee bank accounts. Users see their own uploads (all-scheme users see every upload). */
class BankAccountImportController extends Controller
{
    public function __construct(private BankAccountImportService $import) {}

    public function index(Request $request): View
    {
        $schemes = Scheme::visibleTo($request->user())->orderBy('name')->get();

        return view('employees.bank-import.index', [
            'schemes' => $schemes,
            'scheme' => $schemes->firstWhere('id', (int) $request->query('scheme')),
            'batches' => BankAccountImportBatch::with('scheme')
                ->whereIn('scheme_id', $schemes->pluck('id'))
                ->when(! $request->user()->can('schemes.all'), fn ($q) => $q->where('uploaded_by', $request->user()->id))
                ->latest('id')->paginate(15)->withQueryString(),
        ]);
    }

    public function template(Request $request): Response
    {
        $scheme = $this->scheme($request);
        $name = 'bank-accounts-'.(Str::slug($scheme->name) ?: $scheme->id).'.xlsx';

        return response($this->import->template($scheme), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$name.'"', 'Cache-Control' => 'no-store',
        ]);
    }

    public function upload(Request $request): RedirectResponse
    {
        $scheme = $this->scheme($request);
        $request->validate(['file' => ['required', 'file', 'extensions:xlsx', 'max:'.config('bank.import_max_kb')]],
            ['file.extensions' => 'Upload an Excel .xlsx file (use the downloaded sheet).', 'file.max' => 'The file is too large.']);
        $file = $request->file('file');

        $batch = $this->import->stage($scheme, $file->getRealPath(), $file->getClientOriginalName(), $request->user());

        return redirect()->route('employees.bank-import.show', $batch)->with('status', 'File checked. Review the result, then confirm.');
    }

    public function show(Request $request, BankAccountImportBatch $batch): View
    {
        $this->authorizeBatch($request, $batch);
        $status = in_array($request->query('status'), ['valid', 'error', 'applied'], true) ? $request->query('status') : null;

        return view('employees.bank-import.show', [
            'batch' => $batch, 'status' => $status,
            'rows' => $batch->rows()->when($status, fn ($q, $s) => $q->where('status', $s))->paginate(40)->withQueryString(),
        ]);
    }

    public function apply(Request $request, BankAccountImportBatch $batch): RedirectResponse
    {
        $this->authorizeBatch($request, $batch);
        $n = $this->import->apply($batch, $request->user());

        return redirect()->route('employees.bank-import.show', $batch)->with('status', "{$n} bank ".Str::plural('account', $n).' added.');
    }

    public function discard(Request $request, BankAccountImportBatch $batch): RedirectResponse
    {
        $this->authorizeBatch($request, $batch);
        $this->import->discard($batch);

        return redirect()->route('employees.bank-import.index')->with('status', 'Upload discarded.');
    }

    /** The chosen scheme, only if the user may see it. */
    private function scheme(Request $request): Scheme
    {
        $request->validate(['scheme' => ['required', 'integer']], ['scheme.required' => 'Choose a scheme.']);

        return Scheme::visibleTo($request->user())->findOrFail((int) $request->input('scheme'));
    }

    private function authorizeBatch(Request $request, BankAccountImportBatch $batch): void
    {
        $user = $request->user();
        abort_unless(Scheme::visibleTo($user)->whereKey($batch->scheme_id)->exists()
            && ($user->can('schemes.all') || $batch->uploaded_by === $user->id), 404);
    }
}
