<?php

namespace App\Http\Controllers\Api;

use App\Api\Present;
use App\Http\Controllers\Controller;
use App\Invoicing\InvoiceList;
use App\Models\Company;
use App\Models\Invoice;
use App\Pdf\InvoicePdf;
use App\Pdf\InvoiceView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** The read-only API: the company's invoices, contractors, products and purchase invoices as JSON, and an invoice as a PDF. */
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
