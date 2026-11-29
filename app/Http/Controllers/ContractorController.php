<?php

namespace App\Http\Controllers;

use App\Enums\InvoiceStatus;
use App\Http\Controllers\Concerns\ScopedToCompany;
use App\Http\Requests\ContractorRequest;
use App\Lookup\LookupFailed;
use App\Lookup\WhiteList;
use App\Models\Company;
use App\Models\Contractor;
use App\Models\Invoice;
use B4x\Ksef\Exception\ValidationException;
use B4x\Ksef\Support\Decimal;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ContractorController extends Controller
{
    use ScopedToCompany;

    public function index(): Response|RedirectResponse
    {
        $company = Company::current();
        if ($company === null) {
            return redirect()->route('company.edit');
        }

        // What each buyer has bought and still owes (złoty only: sums of different currencies are not added).
        $sales = $company->invoices()->withSum('payments', 'amount')
            ->whereIn('status', [InvoiceStatus::Issued, InvoiceStatus::Sending, InvoiceStatus::Accepted])->where('kind', 'vat')->whereNotNull('gross_total')->get()->groupBy('contractor_id');

        return Inertia::render('Contractors', [
            'contractors' => $company->contractors()->orderBy('name')->get(['id', 'name', 'nip', 'country', 'address_line1', 'address_line2', 'email'])->map(function (Contractor $c) use ($sales): array {
                $own = $sales[$c->id] ?? new EloquentCollection;
                $owed = $own->where('currency', 'PLN')->reduce(fn (Decimal $sum, Invoice $i): Decimal => $sum->add($i->outstanding()), Decimal::zero());

                return $c->only(['id', 'name', 'nip', 'country', 'address_line1', 'address_line2', 'email']) + [
                    'invoices' => $own->count(),
                    'owed' => $owed->toString(2),
                    'overdue' => $own->contains(fn (Invoice $i): bool => $i->isOverdue()),
                ];
            })->all(),
        ]);
    }

    /** Company data for a NIP from the Ministry of Finance's register, to fill the form. */
    public function lookup(Request $request, WhiteList $register): JsonResponse
    {
        $nip = (string) preg_replace('/\D/', '', (string) $request->query('nip'));

        try {
            $found = $register->find($nip);
        } catch (ValidationException) {
            return response()->json(['message' => __('This is not a valid NIP (check the digits).')], 422);
        } catch (LookupFailed $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return $found === null
            ? response()->json(['message' => __('No taxpayer with this NIP was found in the register.')], 404)
            : response()->json($found);
    }

    public function store(ContractorRequest $request): RedirectResponse
    {
        Company::current()?->contractors()->create($request->validated());

        return back()->with('status', __('Saved.'));
    }

    public function update(ContractorRequest $request, Contractor $contractor): RedirectResponse
    {
        $this->authorizeOwnership($contractor);
        $contractor->update($request->validated());

        return back()->with('status', __('Saved.'));
    }

    public function destroy(Contractor $contractor): RedirectResponse
    {
        $this->authorizeOwnership($contractor);
        $contractor->delete();

        return back()->with('status', __('Deleted.'));
    }
}
