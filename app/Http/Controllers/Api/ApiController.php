<?php

namespace App\Http\Controllers\Api;

use App\Api\Present;
use App\Http\Controllers\Controller;
use App\Http\Requests\InvoiceRequest;
use App\Invoicing\InvoiceList;
use App\Models\Company;
use App\Models\Contractor;
use App\Models\Invoice;
use App\Pdf\InvoicePdf;
use App\Pdf\InvoiceView;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** The API (read, and create drafts with a token that may): the company's invoices, contractors, products and purchase invoices as JSON, and an invoice as a PDF. */
class ApiController extends Controller
{
    public function invoices(Request $request): JsonResponse
    {
        $company = $this->company();
        $f = $request->validate(['filter' => ['nullable', Rule::in(InvoiceList::FILTERS)], 'q' => ['nullable', 'string', 'max:100'], 'per_page' => ['nullable', 'integer', 'between:1,100']]);

        $page = InvoiceList::query($company, $f['filter'] ?? 'all', $f['q'] ?? null)
            ->with('contractor:id,name,nip')->withSum('payments', 'amount')
            ->orderByDesc('issue_date')->orderByDesc('id')->paginate((int) ($f['per_page'] ?? 50))->withQueryString();

        return response()->json($page->through(fn (Invoice $i): array => Present::invoice($i)));
    }

    /**
     * Creates a DRAFT: nothing is issued or sent to KSeF from the API, a person looks at it first. The buyer is an
     * existing contractor (`contractor_id`) or a `buyer` object (found by NIP, made when new). What the company set as
     * invoice defaults (payment term, method, bank account, notes) fills what is left out.
     */
    public function createInvoice(Request $request): JsonResponse
    {
        $company = $this->company();
        $data = $request->validate([
            'contractor_id' => ['required_without:buyer', 'nullable', Rule::exists('contractors', 'id')->where('company_id', $company->id)],
            'buyer' => ['required_without:contractor_id', 'nullable', 'array'],
            'buyer.name' => ['required_with:buyer', 'string', 'max:255'],
            'buyer.nip' => ['nullable', 'digits:10'],
            'buyer.country' => ['nullable', 'alpha:ascii', 'size:2'],
            'buyer.address_line1' => ['required_with:buyer', 'string', 'max:255'],
            'buyer.address_line2' => ['nullable', 'string', 'max:255'],
            'buyer.email' => ['nullable', 'email', 'max:255'],
            'numbering_series_id' => ['nullable', Rule::exists('numbering_series', 'id')->where('company_id', $company->id)],
            'issue_date' => ['nullable', 'date_format:Y-m-d'],
            'sale_date' => ['nullable', 'date_format:Y-m-d'],
            'due_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:issue_date'],
            'payment_method' => ['nullable', Rule::in([1, 2, 3, 4, 5, 6, 7])],
            'bank_account' => ['nullable', 'string', 'min:10', 'max:34'],
            'notes' => ['nullable', 'string', 'max:3500'],
            'lines' => ['required', 'array', 'min:1', 'max:1000'],
            ...InvoiceRequest::lineRules('lines.*.'),
        ]);

        $series = isset($data['numbering_series_id'])
            ? $company->numberingSeries()->findOrFail($data['numbering_series_id'])
            : ($company->numberingSeries()->where('is_default', true)->first() ?? $company->numberingSeries()->orderBy('id')->first());
        if ($series === null) {
            return response()->json(['message' => 'The company has no numbering series yet: make one in the app first.'], 422);
        }

        $invoice = DB::transaction(function () use ($company, $data, $series): Invoice {
            $contractor = isset($data['contractor_id'])
                ? $company->contractors()->findOrFail($data['contractor_id'])
                : $this->buyer($company, $data['buyer']);
            $issue = $data['issue_date'] ?? now()->toDateString();
            $due = $data['due_date'] ?? ($company->default_payment_days !== null ? CarbonImmutable::parse($issue)->addDays($company->default_payment_days)->toDateString() : null);

            $invoice = new Invoice([
                'contractor_id' => $contractor->id, 'numbering_series_id' => $series->id, 'issue_date' => $issue,
                'sale_date' => $data['sale_date'] ?? null, 'due_date' => $due,
                'payment_method' => $data['payment_method'] ?? $company->default_payment_method,
                'bank_account' => $data['bank_account'] ?? $company->default_bank_account,
                'notes' => $data['notes'] ?? $company->default_notes,
                'cash_accounting' => $company->default_cash_accounting,
            ]);
            $invoice->company()->associate($company);
            $invoice->save();
            foreach ($data['lines'] as $position => $line) {
                $invoice->lines()->create([...$line, 'position' => $position + 1, 'unit' => $line['unit'] ?? null]);
            }

            return $invoice;
        });

        return response()->json(['data' => Present::invoice($invoice->load(['contractor:id,name,nip', 'lines']), true)], 201);
    }

    /**
     * @param  array<string, mixed>  $buyer
     */
    private function buyer(Company $company, array $buyer): Contractor
    {
        $nip = $buyer['nip'] ?? null;
        $existing = $nip === null ? null : $company->contractors()->where('nip', $nip)->first();

        return $existing ?? $company->contractors()->create([...$buyer, 'country' => strtoupper((string) ($buyer['country'] ?? 'PL'))]);
    }

    public function invoice(int $id): JsonResponse
    {
        $invoice = $this->company()->invoices()->with(['contractor:id,name,nip', 'lines', 'payments'])->findOrFail($id);

        return response()->json(['data' => Present::invoice($invoice, true)]);
    }

    public function invoicePdf(Request $request, int $id, InvoiceView $view, InvoicePdf $pdf): Response
    {
        $invoice = $this->company()->invoices()->findOrFail($id);
        abort_unless($invoice->isPrintable(), 404);
        $lang = $request->validate(['lang' => ['nullable', 'in:pl,en']])['lang'] ?? 'pl';

        return response($pdf->render($view->sales($invoice), $lang, $invoice->printSettings()), 200, ['Content-Type' => 'application/pdf']);
    }

    public function contractors(): JsonResponse
    {
        return response()->json($this->company()->contractors()->orderBy('name')->paginate(100)->through(fn ($c): array => Present::contractor($c)));
    }

    public function products(): JsonResponse
    {
        return response()->json($this->company()->products()->orderBy('name')->paginate(100)->through(fn ($p): array => Present::product($p)));
    }

    public function purchases(): JsonResponse
    {
        return response()->json($this->company()->receivedInvoices()->orderByDesc('issue_date')->orderByDesc('id')->paginate(50)->through(fn ($r): array => Present::purchase($r)));
    }

    private function company(): Company
    {
        return Company::current() ?? abort(401);
    }
}
