<?php

namespace App\Http\Controllers;

use App\Banking\PaymentMatcher;
use App\Banking\StatementReader;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Payment;
use B4x\Ksef\Support\Decimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** Payments from a bank statement: the file is read, each incoming payment gets a suggested invoice, a person confirms. */
class BankStatementController extends Controller
{
    public function show(): Response|RedirectResponse
    {
        return Company::current() === null ? redirect()->route('company.edit') : Inertia::render('BankStatement');
    }

    /** Reads the file and answers with the payments and what each probably pays. Nothing is saved. */
    public function preview(Request $request, PaymentMatcher $matcher): JsonResponse
    {
        $company = Company::current();
        abort_if($company === null, 404);
        $request->validate(['file' => ['required', 'file', 'max:4096', 'extensions:csv,txt']]);

        try {
            $payments = StatementReader::read((string) $request->file('file')?->getRealPath());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['payments' => $matcher->suggest($company, $payments)]);
    }

    /** Records the payments a person confirmed, each held to what is left on its invoice. */
    public function confirm(Request $request): RedirectResponse
    {
        $company = Company::current();
        abort_if($company === null, 404);
        $data = $request->validate([
            'payments' => ['required', 'array', 'min:1', 'max:500'],
            'payments.*.invoice_id' => ['required', 'integer'],
            'payments.*.amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'payments.*.paid_on' => ['required', 'date_format:Y-m-d'],
            'payments.*.note' => ['nullable', 'string', 'max:255'],
        ]);

        $recorded = 0;
        $skipped = 0;
        foreach ($data['payments'] as $row) {
            $invoice = Invoice::query()->withSum('payments', 'amount')->where('company_id', $company->id)->find($row['invoice_id']);
            if ($invoice === null || ! $invoice->isSale() || Decimal::of((string) $row['amount'])->compare($invoice->outstanding()) > 0) {
                $skipped++; // gone, not a sale, or more than is left: never overpay an invoice

                continue;
            }
            $payment = new Payment(['amount' => $row['amount'], 'paid_on' => $row['paid_on'], 'note' => $row['note'] ?? __('Bank statement')]);
            $payment->company_id = $company->id;
            $invoice->payments()->save($payment);
            $recorded++;
        }

        return redirect()->route('invoices.index')->with('status', __(':count payment(s) recorded.', ['count' => $recorded]).($skipped > 0 ? ' '.__(':count skipped (more than is left to pay).', ['count' => $skipped]) : ''));
    }
}
