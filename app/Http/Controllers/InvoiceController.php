<?php

namespace App\Http\Controllers;

use App\Enums\InvoiceStatus;
use App\Enums\OfflineMode;
use App\Http\Controllers\Concerns\ScopedToCompany;
use App\Http\Requests\InvoiceRequest;
use App\Invoicing\Currencies;
use App\Invoicing\InvoiceCheck;
use App\Invoicing\InvoiceList;
use App\Invoicing\InvoiceNotReady;
use App\Invoicing\InvoiceQr;
use App\Invoicing\InvoiceRow;
use App\Invoicing\IssueInvoice;
use App\Invoicing\OfflineDeadlines;
use App\Invoicing\PaymentLabel;
use App\Invoicing\SdkInvoiceFactory;
use App\Invoicing\Totals;
use App\Jobs\PollInvoiceStatusJob;
use App\Jobs\SendInvoiceJob;
use App\Ksef\AvailabilityMonitor;
use App\Ksef\AvailabilityState;
use App\Ksef\KsefGateway;
use App\Lookup\LookupFailed;
use App\Lookup\NbpRates;
use App\Models\Company;
use App\Models\Invoice;
use App\Pdf\InvoicePdf;
use App\Pdf\InvoiceView;
use B4x\Ksef\Invoice\Gtu;
use B4x\Ksef\Invoice\PaymentMethod;
use B4x\Ksef\Invoice\VatRate;
use B4x\Ksef\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InvoiceController extends Controller
{
    use ScopedToCompany;

    public function index(Request $request): Response|RedirectResponse
    {
        $company = Company::current();
        if ($company === null) {
            return redirect()->route('company.edit');
        }
        $filters = $request->validate(['filter' => ['nullable', Rule::in(InvoiceList::FILTERS)], 'q' => ['nullable', 'string', 'max:100']]);
        $filter = $filters['filter'] ?? 'all';
        $search = $filters['q'] ?? null;

        $invoices = InvoiceList::query($company, $filter, $search)
            ->with('contractor:id,name')->withSum('payments', 'amount')
            ->orderByDesc('issue_date')->orderByDesc('id')
            ->paginate(30)->withQueryString();

        return Inertia::render('Invoices', [
            'invoices' => $invoices->through(fn (Invoice $i): array => InvoiceRow::of($i)),
            'filters' => ['filter' => $filter, 'q' => $search ?? ''],
            'counts' => InvoiceList::counts($company, $search),
            'total' => $company->invoices()->count(),
        ]);
    }

    public function create(Request $request): Response|RedirectResponse
    {
        $company = Company::current();
        if ($company === null) {
            return redirect()->route('company.edit');
        }

        return $this->form($company, null, in_array($request->query('kind'), ['proforma', 'advance', 'settlement'], true) ? (string) $request->query('kind') : 'vat');
    }

    public function edit(Invoice $invoice): Response|RedirectResponse
    {
        $this->authorizeOwnership($invoice);
        if (! $invoice->isDraft()) {
            return redirect()->route('invoices.show', $invoice);
        }

        return $this->form($invoice->company, $invoice->load(['lines', 'company', 'contractor', 'series']));
    }

    public function show(Invoice $invoice): Response|RedirectResponse
    {
        $this->authorizeOwnership($invoice);
        if ($invoice->isDraft()) {
            return redirect()->route('invoices.edit', $invoice);
        }

        $invoice->load(['lines', 'series', 'corrections', 'corrected', 'contractor', 'emails', 'convertedFrom', 'advances']);
        $lines = $invoice->lines->map(fn ($l): array => [
            'name' => $l->name,
            'unit' => $l->unit ?? '',
            'quantity' => SdkInvoiceFactory::trim($l->quantity),
            'unit_net_price' => SdkInvoiceFactory::trim($l->unit_net_price),
            'vat_rate' => $l->vat_rate,
            'gtu' => $l->gtu ?? '',
        ])->all();

        $before = $invoice->isCorrection()
            ? $invoice->stateBefore()->map(fn ($l): array => $l->only(['name', 'quantity', 'unit_net_price', 'vat_rate']))->all()
            : [];

        return Inertia::render('InvoiceShow', [
            'invoice' => [
                'id' => $invoice->id,
                'kind' => $invoice->kind,
                'advance' => $invoice->isAdvance() ? ['amount' => $invoice->advance_amount, 'rate' => $invoice->advance_rate, 'paid_on' => $invoice->advance_paid_on?->toDateString(), 'can_settle' => $invoice->canBeSettled()] : null,
                'settles' => $invoice->isSettlement() ? $invoice->advances->map(fn (Invoice $a): array => ['id' => $a->id, 'number' => $a->number, 'amount' => $a->advance_amount])->values()->all() : [],
                'settled_by' => Invoice::query()->whereHas('advances', fn ($q) => $q->where('advance_id', $invoice->id))->get(['id', 'number'])->map(fn (Invoice $i): array => ['id' => $i->id, 'number' => $i->number])->all(),
                'split_payment' => $invoice->split_payment,
                'cash_accounting' => $invoice->cash_accounting,
                'exemption_basis' => $invoice->exemption_basis,
                'converted_from' => $invoice->convertedFrom === null ? null : ['id' => $invoice->convertedFrom->id, 'number' => $invoice->convertedFrom->number],
                'converted_to' => Invoice::query()->where('converted_from_id', $invoice->id)->get(['id', 'number'])->map(fn (Invoice $i): array => ['id' => $i->id, 'number' => $i->number])->all(),
                'number' => $invoice->number,
                'status' => $invoice->status->value,
                'status_label' => $invoice->status->label(),
                'status_tone' => $invoice->status->tone(),
                'issue_date' => $invoice->issue_date->toDateString(),
                'sale_date' => $invoice->sale_date?->toDateString(),
                'due_date' => $invoice->due_date?->toDateString(),
                'payment_method' => $invoice->payment_method === null ? null : __(PaymentLabel::of(PaymentMethod::from($invoice->payment_method))),
                'bank_account' => $invoice->bank_account,
                'notes' => $invoice->notes,
                'currency' => $invoice->currency,
                'issued_at' => $invoice->issued_at?->toIso8601String(),
                'parties' => $invoice->snapshot,
                'lines' => $lines,
                'xml' => self::pretty((string) $invoice->xml),
                'ksef' => [
                    'number' => $invoice->ksef_number,
                    'code' => $invoice->ksef_status_code,
                    'description' => $invoice->ksef_status_description,
                    'error' => $invoice->ksef_error,
                    'sent_at' => $invoice->sent_at?->toIso8601String(),
                    'accepted_at' => $invoice->accepted_at?->toIso8601String(),
                    'has_upo' => $invoice->upo_xml !== null,
                    'can_check' => $invoice->status === InvoiceStatus::Sending && $invoice->submission() !== null,
                ],
            ],
            'offline' => $invoice->offline_mode === null ? null : [
                'mode' => $invoice->offline_mode->value,
                'label' => $invoice->offline_mode->label(),
                'hint' => $invoice->offline_mode->hint(),
                'needs_anchor' => $invoice->offline_mode->needsAnchor(),
                'anchor_date' => $invoice->offline_anchor_date?->toDateString(),
                'deadline' => $invoice->offline_deadline?->toIso8601String(),
                'overdue' => $invoice->offline_deadline !== null && $invoice->offline_deadline->isPast() && $invoice->status === InvoiceStatus::Issued,
            ],
            'correction' => [
                'can_correct' => $invoice->canBeCorrected(),
                'of' => $invoice->isCorrection() ? ['id' => $invoice->corrected->id, 'number' => $invoice->corrected->number, 'issue_date' => $invoice->corrected->issue_date->toDateString(), 'reason' => $invoice->correction_reason, 'before' => $invoice->stateBefore()->map(fn ($l): array => ['name' => $l->name, 'unit' => $l->unit ?? '', 'quantity' => SdkInvoiceFactory::trim($l->quantity), 'unit_net_price' => SdkInvoiceFactory::trim($l->unit_net_price), 'vat_rate' => $l->vat_rate])->values()] : null,
                'list' => $invoice->corrections->map(fn (Invoice $c): array => ['id' => $c->id, 'number' => $c->number, 'status_label' => $c->status->label(), 'status_tone' => $c->status->tone(), 'gross' => $c->gross_total])->all(),
            ],
            'payment' => [
                'status' => $invoice->paymentStatus()->value,
                'label' => $invoice->paymentStatus()->label(),
                'tone' => $invoice->paymentStatus()->tone(),
                'overdue' => $invoice->isOverdue(),
                'gross' => $invoice->gross_total,
                'paid' => $invoice->paidAmount()->toString(2),
                'outstanding' => $invoice->outstanding()->toString(2),
                'items' => $invoice->payments->map(fn ($p): array => ['id' => $p->id, 'amount' => $p->amount, 'paid_on' => $p->paid_on->toDateString(), 'note' => $p->note])->all(),
            ],
            'email' => [
                'can_send' => $invoice->isPrintable(),
                'to' => $invoice->contractor->email ?? '',
                'subject' => __('Invoice :number from :company', ['number' => (string) $invoice->number, 'company' => $invoice->company->name]),
                'message' => __("Hello,\n\nPlease find invoice :number attached.\n\nBest regards,\n:company", ['number' => (string) $invoice->number, 'company' => $invoice->company->name]),
                // A polite nudge for an invoice that is late: what is owed, since when, and where to pay.
                'can_remind' => $invoice->isPrintable() && $invoice->isOverdue(),
                'reminder_subject' => __('Payment reminder: invoice :number', ['number' => (string) $invoice->number]),
                'reminder_message' => __("Hello,\n\nOur records show that invoice :number is still unpaid: :amount was due on :due.\n:account\nIf you have already paid, please ignore this message. The invoice is attached again.\n\nBest regards,\n:company", [
                    'number' => (string) $invoice->number, 'amount' => $invoice->outstanding()->toString(2).' '.$invoice->currency, 'due' => $invoice->due_date?->toDateString() ?? '',
                    'account' => $invoice->bank_account !== null && $invoice->bank_account !== '' ? __('Account: :account', ['account' => $invoice->bank_account])."\n" : '', 'company' => $invoice->company->name,
                ]),
                'sent' => $invoice->emails->map(fn ($e): array => ['to' => $e->to, 'at' => $e->created_at->toIso8601String()])->all(),
            ],
            'share_url' => $invoice->isPrintable() ? URL::temporarySignedRoute('invoices.shared', now()->addDays(30), ['invoice' => $invoice->id, 'lang' => app()->getLocale() === 'en' ? 'en' : 'pl']) : null,
            'today' => now()->toDateString(),
            'qr' => app(InvoiceQr::class)->for($invoice->loadMissing('company')),
            'canSend' => $invoice->status === InvoiceStatus::Issued && ! $invoice->company->needsSigningIn(),
            'needsSigning' => $invoice->company->needsSigningIn(),
            'totals' => Totals::of($lines, $invoice->currency, $before, $invoice->exchange_rate === null ? null : SdkInvoiceFactory::trim($invoice->exchange_rate)),
            'exchange' => $invoice->currency === 'PLN' ? null : ['rate' => $invoice->exchange_rate === null ? null : SdkInvoiceFactory::trim($invoice->exchange_rate), 'date' => $invoice->exchange_rate_date?->toDateString()],
        ]);
    }

    public function issue(Request $request, Invoice $invoice, IssueInvoice $issue): RedirectResponse
    {
        $this->authorizeOwnership($invoice);

        $data = $request->validate([
            'mode' => ['nullable', Rule::enum(OfflineMode::class)],
            'anchor_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $mode = isset($data['mode']) ? OfflineMode::from($data['mode']) : null;
        $anchor = isset($data['anchor_date']) ? new \DateTimeImmutable($data['anchor_date']) : null;

        try {
            $issued = $issue($invoice, $mode, $anchor);
        } catch (InvoiceNotReady $e) {
            return back()->withErrors(['issue' => implode("\n", $e->problems)]);
        }

        return redirect()->route('invoices.show', $issued)->with('status', __('Invoice issued: :number', ['number' => (string) $issued->number]));
    }

    /** The reason for issuing offline that fits what KSeF is doing right now: an announced failure or maintenance, else the owner's choice. */
    private static function suggestedMode(): OfflineMode
    {
        $company = Company::current();
        $state = $company === null ? null : app(AvailabilityMonitor::class)->current($company)?->state;

        return match ($state) {
            AvailabilityState::Failure => OfflineMode::Emergency,
            AvailabilityState::TotalFailure => OfflineMode::TotalFailure,
            AvailabilityState::Maintenance => OfflineMode::Unavailability,
            default => OfflineMode::Offline24,
        };
    }

    /** Says when the failure or unavailability ended, so that the delivery deadline can be counted. */
    public function offlineAnchor(Request $request, Invoice $invoice, OfflineDeadlines $deadlines): RedirectResponse
    {
        $this->authorizeOwnership($invoice);
        abort_unless($invoice->offline_mode?->needsAnchor() === true && $invoice->status === InvoiceStatus::Issued, 403);

        $data = $request->validate(['anchor_date' => ['required', 'date_format:Y-m-d']]);
        $anchor = new \DateTimeImmutable($data['anchor_date']);
        $invoice->forceFill([
            'offline_anchor_date' => $anchor,
            'offline_deadline' => $deadlines->for($invoice->offline_mode, $invoice->issue_date, $anchor),
        ])->save();

        return back()->with('status', __('The delivery deadline was set.'));
    }

    /** Hands every offline invoice that waits for delivery to KSeF. */
    public function sendOffline(): RedirectResponse
    {
        $company = Company::current();
        abort_if($company === null, 404);
        if ($company->needsSigningIn()) {
            return back()->withErrors(['send' => __('Sign in to KSeF first: the signed login has expired or was never made.')]);
        }

        $sent = 0;
        foreach ($company->invoices()->where('status', InvoiceStatus::Issued)->whereNotNull('offline_mode')->pluck('id') as $id) {
            // The same atomic claim as the single button: nothing is handed over twice.
            $claimed = Invoice::query()->whereKey($id)->where('status', InvoiceStatus::Issued)
                ->update(['status' => InvoiceStatus::Sending, 'ksef_error' => null, 'sent_at' => now()]);
            if ($claimed === 1) {
                SendInvoiceJob::dispatch($id);
                $sent++;
            }
        }

        return back()->with('status', trans_choice('{0} No offline invoices are waiting.|{1} Sending one offline invoice to KSeF…|[2,*] Sending :count offline invoices to KSeF…', $sent, ['count' => $sent]));
    }

    /** Hands the issued invoice to KSeF in the background; the page follows its status. */
    public function send(Invoice $invoice): RedirectResponse
    {
        $this->authorizeOwnership($invoice);
        abort_if($invoice->isProforma(), 404); // a proforma never goes to KSeF

        if ($invoice->company->needsSigningIn()) {
            return back()->withErrors(['send' => __('Sign in to KSeF first: the signed login has expired or was never made.')]);
        }

        // One atomic step: two clicks, or two tabs, hand the invoice over once.
        $claimed = Invoice::query()->whereKey($invoice->id)->where('status', InvoiceStatus::Issued)
            ->update(['status' => InvoiceStatus::Sending, 'ksef_error' => null, 'sent_at' => now()]);
        if ($claimed === 0) {
            return back()->withErrors(['send' => __('This invoice is not waiting to be sent.')]);
        }

        SendInvoiceJob::dispatch($invoice->id);

        return back()->with('status', __('Sending to KSeF…'));
    }

    /** Asks KSeF again for its verdict on an invoice that is still being checked. */
    public function check(Invoice $invoice): RedirectResponse
    {
        $this->authorizeOwnership($invoice);
        abort_unless($invoice->status === InvoiceStatus::Sending && $invoice->submission() !== null, 403);

        $invoice->forceFill(['poll_attempts' => 0, 'ksef_error' => null])->save();
        PollInvoiceStatusJob::dispatch($invoice->id);

        return back();
    }

    /** The official confirmation of receipt; fetched from KSeF the first time it is asked for. */
    public function upo(Invoice $invoice, KsefGateway $gateway): StreamedResponse|RedirectResponse
    {
        $this->authorizeOwnership($invoice);
        abort_unless($invoice->status === InvoiceStatus::Accepted && $invoice->submission() !== null, 404);

        if ($invoice->upo_xml === null) {
            $upo = $gateway->upo($invoice->company, $invoice->submission());
            if ($upo === null) {
                return back()->withErrors(['send' => __('The confirmation (UPO) is not available yet. Try again in a moment.')]);
            }
            $invoice->forceFill(['upo_xml' => $upo])->save();
        }

        $name = 'UPO-'.preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $invoice->ksef_number).'.xml';

        return response()->streamDownload(function () use ($invoice): void {
            echo $invoice->upo_xml;
        }, $name, ['Content-Type' => 'application/xml; charset=utf-8']);
    }

    /** The UPO as a readable PDF (the signed XML stays the official document). */
    public function upoPdf(Request $request, Invoice $invoice, KsefGateway $gateway, InvoicePdf $pdf): HttpResponse|RedirectResponse
    {
        $this->authorizeOwnership($invoice);
        abort_unless($invoice->status === InvoiceStatus::Accepted && $invoice->submission() !== null, 404);

        if ($invoice->upo_xml === null) {
            $upo = $gateway->upo($invoice->company, $invoice->submission());
            if ($upo === null) {
                return back()->withErrors(['send' => __('The confirmation (UPO) is not available yet. Try again in a moment.')]);
            }
            $invoice->forceFill(['upo_xml' => $upo])->save();
        }
        $locale = $request->validate(['lang' => ['nullable', 'in:pl,en']])['lang'] ?? app()->getLocale();

        try {
            $content = $pdf->renderUpo((string) $invoice->upo_xml, $locale);
        } catch (\InvalidArgumentException) {
            return back()->withErrors(['send' => __('This is not a KSeF confirmation of receipt.')]);
        }

        return response($content, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="UPO-'.preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $invoice->ksef_number).'.pdf"']);
    }

    /** A new draft with the same buyer, series and lines: the way on after a rejection, and a time saver otherwise. */
    public function duplicate(Invoice $invoice): RedirectResponse
    {
        $this->authorizeOwnership($invoice);

        $copy = DB::transaction(function () use ($invoice): Invoice {
            $copy = new Invoice([
                'contractor_id' => $invoice->contractor_id,
                'numbering_series_id' => $invoice->numbering_series_id,
                'issue_date' => now()->toDateString(),
                'payment_method' => $invoice->payment_method,
                'bank_account' => $invoice->bank_account,
                'notes' => $invoice->notes,
                'invoice_template_id' => $invoice->invoice_template_id,
                'split_payment' => $invoice->split_payment,
                'cash_accounting' => $invoice->cash_accounting,
                'exemption_basis' => $invoice->exemption_basis,
                'due_date' => $invoice->due_date !== null ? now()->addDays((int) $invoice->issue_date->diffInDays($invoice->due_date))->toDateString() : null,
            ]);
            $copy->company()->associate($invoice->company);
            $copy->save();
            foreach ($invoice->lines as $line) {
                $copy->lines()->create($line->only(['position', 'name', 'unit', 'quantity', 'unit_net_price', 'vat_rate', 'gtu']));
            }

            return $copy;
        });

        return redirect()->route('invoices.edit', $copy)->with('status', __('A new draft was made from :number.', ['number' => (string) $invoice->number]));
    }

    /** The NBP rate for a currency before a day: what the VAT of a foreign-currency invoice is converted with. */
    public function rate(Request $request, NbpRates $nbp): JsonResponse
    {
        $data = $request->validate(['currency' => ['required', 'in:'.implode(',', array_diff(Currencies::CODES, ['PLN']))], 'date' => ['required', 'date_format:Y-m-d']]);

        try {
            return response()->json($nbp->before($data['currency'], CarbonImmutable::parse($data['date'])));
        } catch (LookupFailed $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    /** A VAT invoice draft made from a proforma: the same buyer and lines, in the company's default series. */
    public function convert(Invoice $invoice): RedirectResponse
    {
        $this->authorizeOwnership($invoice);
        abort_unless($invoice->isProforma() && ! $invoice->isDraft(), 403);

        $existing = Invoice::query()->where('converted_from_id', $invoice->id)->first();
        if ($existing !== null) {
            return redirect()->route($existing->isDraft() ? 'invoices.edit' : 'invoices.show', $existing);
        }

        $draft = DB::transaction(function () use ($invoice): Invoice {
            $series = $invoice->company->numberingSeries()->where('is_default', true)->first() ?? $invoice->series;
            $draft = new Invoice([
                'contractor_id' => $invoice->contractor_id,
                'numbering_series_id' => $series->id,
                'issue_date' => now()->toDateString(),
                'sale_date' => $invoice->sale_date?->toDateString(),
                'due_date' => $invoice->due_date?->toDateString(),
                'payment_method' => $invoice->payment_method,
                'bank_account' => $invoice->bank_account,
                'notes' => $invoice->notes,
                'invoice_template_id' => $invoice->invoice_template_id,
                'currency' => $invoice->currency,
                'exchange_rate' => $invoice->exchange_rate,
                'exchange_rate_date' => $invoice->exchange_rate_date?->toDateString(),
                'split_payment' => $invoice->split_payment,
                'cash_accounting' => $invoice->cash_accounting,
                'exemption_basis' => $invoice->exemption_basis,
            ]);
            $draft->company_id = $invoice->company_id;
            $draft->converted_from_id = $invoice->id;
            $draft->save();
            foreach ($invoice->lines as $line) {
                $draft->lines()->create($line->only(['position', 'name', 'unit', 'quantity', 'unit_net_price', 'vat_rate', 'gtu']));
            }

            return $draft;
        });

        return redirect()->route('invoices.edit', $draft)->with('status', __('A VAT invoice draft was made from :number.', ['number' => (string) $invoice->number]));
    }

    /** A settlement (final) invoice draft for an accepted advance invoice: the same buyer and currency, the advance already chosen. */
    public function settle(Invoice $invoice): RedirectResponse
    {
        $this->authorizeOwnership($invoice);
        abort_unless($invoice->canBeSettled(), 403);

        $draft = DB::transaction(function () use ($invoice): Invoice {
            $series = $invoice->company->numberingSeries()->where('is_default', true)->first() ?? $invoice->series;
            $draft = new Invoice([
                'contractor_id' => $invoice->contractor_id,
                'numbering_series_id' => $series->id,
                'issue_date' => now()->toDateString(),
                'sale_date' => now()->toDateString(),
                'currency' => $invoice->currency,
                'exchange_rate' => $invoice->exchange_rate,
                'exchange_rate_date' => $invoice->exchange_rate_date?->toDateString(),
                'payment_method' => $invoice->payment_method,
                'bank_account' => $invoice->bank_account,
                'invoice_template_id' => $invoice->invoice_template_id,
                'kind' => 'settlement',
            ]);
            $draft->company_id = $invoice->company_id;
            $draft->save();
            $draft->advances()->attach($invoice->id);
            foreach ($invoice->lines as $line) {
                $draft->lines()->create($line->only(['position', 'name', 'unit', 'quantity', 'unit_net_price', 'vat_rate', 'gtu']));
            }

            return $draft;
        });

        return redirect()->route('invoices.edit', $draft)->with('status', __('A final invoice draft was made for :number.', ['number' => (string) $invoice->number]));
    }

    /** A draft correction of an accepted invoice, starting from the lines as they stand. An unfinished one is continued, not doubled. */
    public function correct(Invoice $invoice): RedirectResponse
    {
        $this->authorizeOwnership($invoice);
        abort_unless($invoice->canBeCorrected(), 403);

        $draft = $invoice->corrections()->where('status', InvoiceStatus::Draft)->first();
        if ($draft === null) {
            $draft = DB::transaction(function () use ($invoice): Invoice {
                $draft = new Invoice([
                    'contractor_id' => $invoice->contractor_id,
                    'numbering_series_id' => $invoice->numbering_series_id,
                    'issue_date' => now()->toDateString(),
                    'sale_date' => $invoice->sale_date?->toDateString(),
                    'payment_method' => $invoice->payment_method,
                    'bank_account' => $invoice->bank_account,
                    'invoice_template_id' => $invoice->invoice_template_id,
                    'split_payment' => $invoice->split_payment,
                    'cash_accounting' => $invoice->cash_accounting,
                    'exemption_basis' => $invoice->exemption_basis,
                    'correction_type' => 1,
                ]);
                $draft->company_id = $invoice->company_id;
                $draft->corrects_invoice_id = $invoice->id;
                $draft->currency = $invoice->currency;
                $draft->exchange_rate = $invoice->exchange_rate;
                $draft->exchange_rate_date = $invoice->exchange_rate_date;
                $draft->save();
                foreach ($invoice->currentLines() as $line) {
                    $draft->lines()->create($line->only(['position', 'name', 'unit', 'quantity', 'unit_net_price', 'vat_rate', 'gtu']));
                }

                return $draft;
            });
        }

        return redirect()->route('invoices.edit', $draft);
    }

    /** The PDF behind a signed link (made on the invoice page): what a buyer opens without an account. The language is part of the signature. */
    public function sharedPdf(Request $request, Invoice $invoice, InvoiceView $view, InvoicePdf $pdf): HttpResponse
    {
        abort_unless($invoice->isPrintable(), 404);
        $locale = $request->query('lang') === 'en' ? 'en' : 'pl';
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $invoice->number).'.pdf';

        return response($pdf->render($view->sales($invoice), $locale, $invoice->printSettings()), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function pdf(Request $request, Invoice $invoice, InvoiceView $view, InvoicePdf $pdf): HttpResponse
    {
        $this->authorizeOwnership($invoice);
        abort_if($invoice->isDraft(), 404);

        $locale = $request->validate(['lang' => ['nullable', 'in:pl,en']])['lang'] ?? app()->getLocale();
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $invoice->number).'.pdf';

        return response($pdf->render($view->sales($invoice), $locale, $invoice->printSettings()), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$name.'"',
        ]);
    }

    public function xml(Invoice $invoice): StreamedResponse
    {
        $this->authorizeOwnership($invoice);
        abort_if($invoice->xml === null, 404);

        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $invoice->number).'.xml';

        return response()->streamDownload(function () use ($invoice): void {
            echo $invoice->xml;
        }, $name, ['Content-Type' => 'application/xml; charset=utf-8']);
    }

    public function store(InvoiceRequest $request): RedirectResponse
    {
        $company = Company::current();
        abort_if($company === null, 404);

        $invoice = DB::transaction(function () use ($request, $company): Invoice {
            $invoice = new Invoice($request->safe()->except(['lines', 'advance_ids']));
            $invoice->company()->associate($company);
            $invoice->save();
            $this->saveLines($invoice, $request->validated('lines'));
            $invoice->advances()->sync($invoice->isSettlement() ? ($request->validated('advance_ids') ?? []) : []);

            return $invoice;
        });

        return redirect()->route('invoices.edit', $invoice)->with('status', __('Draft saved.'));
    }

    public function update(InvoiceRequest $request, Invoice $invoice): RedirectResponse
    {
        $this->authorizeOwnership($invoice);
        abort_unless($invoice->isDraft(), 403);

        DB::transaction(function () use ($request, $invoice): void {
            $data = $request->safe()->except(['lines', 'kind', 'advance_ids']); // what an invoice is does not change after it is made
            if ($invoice->isCorrection()) {
                // A correction is about the same sale: the buyer and the series do not change.
                $data['contractor_id'] = $invoice->contractor_id;
                $data['currency'] = $invoice->currency;
                $data['correction_type'] = $data['correction_type'] ?? $invoice->correction_type;
            }
            $invoice->update($data);
            $invoice->lines()->delete();
            $this->saveLines($invoice, $request->validated('lines'));
            if ($invoice->isSettlement()) {
                $invoice->advances()->sync($request->validated('advance_ids') ?? []);
            }
        });

        return redirect()->route('invoices.edit', $invoice)->with('status', __('Draft saved.'));
    }

    public function destroy(Invoice $invoice): RedirectResponse
    {
        $this->authorizeOwnership($invoice);
        abort_unless($invoice->isDraft(), 403);
        $invoice->delete();

        return redirect()->route('invoices.index')->with('status', __('Draft deleted.'));
    }

    /** The totals of the lines as typed so far, from the SDK, without saving anything. */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'currency' => ['nullable', 'string', 'size:3'],
            'invoice_id' => ['nullable', 'integer'],
            'exchange_rate' => ['nullable', 'numeric', 'gt:0', 'decimal:0,6'],
            'kind' => ['nullable', 'in:vat,proforma,advance,settlement'],
            'advance_amount' => ['nullable', 'numeric', 'gt:0', 'decimal:0,2'],
            'advance_rate' => ['nullable', Rule::enum(VatRate::class)],
            'advance_ids' => ['nullable', 'array'],
            'advance_ids.*' => ['integer'],
            'lines' => ['present', 'array', 'max:1000'],
            ...InvoiceRequest::lineRules('lines.*.'),
        ]);

        // A correction's totals are the difference to the invoice it corrects.
        $before = [];
        $draft = isset($data['invoice_id']) ? Invoice::query()->where('company_id', Company::current()?->id)->find($data['invoice_id']) : null;
        if ($draft !== null && $draft->isCorrection()) {
            $before = $draft->stateBefore()->map(fn ($l): array => $l->only(['name', 'quantity', 'unit_net_price', 'vat_rate']))->all();
        }

        $currency = $data['currency'] ?? 'PLN';
        $rate = $currency === 'PLN' ? null : ($data['exchange_rate'] ?? null);

        if (($data['kind'] ?? null) === 'advance') {
            if (! isset($data['advance_amount'], $data['advance_rate'])) {
                return response()->json(['message' => 'incomplete'], 422);
            }

            return response()->json(Totals::advance((string) $data['advance_amount'], (string) $data['advance_rate'], $currency, $rate === null ? null : (string) $rate));
        }

        if (($data['kind'] ?? null) === 'settlement') {
            $totals = Totals::of($data['lines'], $currency, [], $rate === null ? null : (string) $rate);
            $paid = Decimal::zero();
            foreach (Invoice::query()->where('company_id', Company::current()?->id)->whereIn('id', $data['advance_ids'] ?? [])->get() as $advance) {
                $paid = $paid->add(Decimal::of((string) $advance->advance_amount));
            }
            $left = Decimal::of($totals['gross'])->subtract($paid);

            return response()->json($totals + ['advances_paid' => $paid->toString(2), 'to_pay' => ($left->isNegative() ? Decimal::zero() : $left)->toString(2)]);
        }

        return response()->json(Totals::of($data['lines'], $currency, $before, $currency === 'PLN' ? null : ($data['exchange_rate'] ?? null)));
    }

    private function form(Company $company, ?Invoice $invoice, string $kind = 'vat'): Response
    {
        return Inertia::render('InvoiceForm', [
            'kind' => $invoice !== null ? $invoice->kind : $kind,
            'invoice' => $invoice === null ? null : [
                'id' => $invoice->id,
                'number' => $invoice->number,
                'contractor_id' => $invoice->contractor_id,
                'numbering_series_id' => $invoice->numbering_series_id,
                'issue_date' => $invoice->issue_date->toDateString(),
                'sale_date' => $invoice->sale_date?->toDateString() ?? '',
                'due_date' => $invoice->due_date?->toDateString() ?? '',
                'payment_method' => $invoice->payment_method === null ? '' : (string) $invoice->payment_method,
                'bank_account' => $invoice->bank_account ?? '',
                'notes' => $invoice->notes ?? '',
                'invoice_template_id' => $invoice->invoice_template_id === null ? '' : (string) $invoice->invoice_template_id,
                'split_payment' => $invoice->split_payment,
                'cash_accounting' => $invoice->cash_accounting,
                'exemption_basis' => $invoice->exemption_basis ?? '',
                'advance_amount' => $invoice->advance_amount === null ? '' : SdkInvoiceFactory::trim($invoice->advance_amount),
                'advance_rate' => $invoice->advance_rate ?? '23',
                'advance_paid_on' => $invoice->advance_paid_on?->toDateString() ?? '',
                'advance_ids' => $invoice->advances->pluck('id')->all(),
                'lines' => $invoice->lines->map(fn ($l): array => [
                    'name' => $l->name,
                    'unit' => $l->unit ?? '',
                    'quantity' => SdkInvoiceFactory::trim($l->quantity),
                    'unit_net_price' => SdkInvoiceFactory::trim($l->unit_net_price),
                    'vat_rate' => $l->vat_rate,
                    'gtu' => $l->gtu ?? '',
                ]),
                'correction' => $invoice->isCorrection() ? [
                    'of_id' => $invoice->corrected->id,
                    'of_number' => $invoice->corrected->number,
                    'of_date' => $invoice->corrected->issue_date->toDateString(),
                    'reason' => $invoice->correction_reason ?? '',
                    'type' => (string) $invoice->correction_type,
                    'before' => $invoice->stateBefore()->map(fn ($l): array => [
                        'name' => $l->name,
                        'unit' => $l->unit ?? '',
                        'quantity' => SdkInvoiceFactory::trim($l->quantity),
                        'unit_net_price' => SdkInvoiceFactory::trim($l->unit_net_price),
                        'vat_rate' => $l->vat_rate,
                    ])->values(),
                ] : null,
                'problems' => app(InvoiceCheck::class)->problems($invoice),
                'preview_number' => $invoice->series->preview($invoice->issue_date),
            ],
            'seller' => [
                'name' => $company->name,
                'nip' => $company->nip,
                'address' => trim($company->address_line1.', '.$company->address_line2, ', '),
                'email' => $company->email,
            ],
            'offline' => [
                'available' => $company->canIssueOffline(),
                'modes' => array_map(fn (OfflineMode $m): array => ['value' => $m->value, 'label' => $m->label(), 'hint' => $m->hint(), 'needs_anchor' => $m->needsAnchor(), 'needs_certificate' => $m->usesQr()], OfflineMode::cases()),
                'suggested' => self::suggestedMode()->value,
            ],
            'templates' => $company->templates()->orderByDesc('is_default')->orderBy('name')->get(['id', 'name', 'is_default']),
            'today' => now()->toDateString(),
            'defaults' => [
                'payment_days' => $company->default_payment_days,
                'payment_method' => $company->default_payment_method === null ? '6' : (string) $company->default_payment_method,
                'bank_account' => $company->default_bank_account ?? '',
                'notes' => $company->default_notes ?? '',
                'cash_accounting' => $company->default_cash_accounting,
            ],
            'defaultSeriesId' => $company->numberingSeries()->where('is_default', true)->value('id'),
            'contractors' => $company->contractors()->orderBy('name')->get(['id', 'name', 'nip', 'address_line1', 'address_line2', 'country']),
            'series' => $company->numberingSeries()->orderBy('name')->get(['id', 'name']),
            'products' => $company->products()->orderBy('name')->get(['id', 'name', 'unit', 'net_price', 'vat_rate', 'gtu']),
            'advanceCandidates' => $company->invoices()->where('kind', 'advance')->where('status', InvoiceStatus::Accepted)->whereNotNull('ksef_number')->with('contractor:id,name')->orderByDesc('issue_date')->get()->map(fn (Invoice $a): array => ['id' => $a->id, 'number' => $a->number, 'contractor_id' => $a->contractor_id, 'currency' => $a->currency, 'amount' => $a->advance_amount])->all(),
            'currencies' => Currencies::CODES,
            'gtuCodes' => array_map(static fn (Gtu $g): string => $g->value, Gtu::cases()),
            'vatRates' => array_map(static fn (VatRate $r): string => $r->value, VatRate::cases()),
            'paymentMethods' => array_map(static fn (PaymentMethod $m): array => ['value' => (string) $m->value, 'label' => __(PaymentLabel::of($m))], PaymentMethod::cases()),
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function saveLines(Invoice $invoice, array $lines): void
    {
        foreach ($lines as $position => $line) {
            $invoice->lines()->create([...$line, 'position' => $position + 1, 'unit' => $line['unit'] ?? null]);
        }
    }

    /** The document indented for reading. Only for display: what is stored and downloaded is byte for byte what KSeF gets. */
    private static function pretty(string $xml): string
    {
        $dom = new \DOMDocument;
        $dom->preserveWhiteSpace = false;
        $dom->formatOutput = true;

        return $dom->loadXML($xml) ? (string) $dom->saveXML() : $xml;
    }
}
