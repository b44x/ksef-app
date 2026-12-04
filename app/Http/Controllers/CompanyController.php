<?php

namespace App\Http\Controllers;

use App\Actions\SaveCompany;
use App\Enums\AuthMethod;
use App\Enums\KsefEnvironment;
use App\Http\Requests\CompanyRequest;
use App\Invoicing\PaymentLabel;
use App\Ksef\KsefGateway;
use App\Models\Company;
use B4x\Ksef\Invoice\PaymentMethod;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CompanyController extends Controller
{
    public function edit(): Response
    {
        $company = Company::current();

        return Inertia::render('Company', [
            // The stored secrets never leave the server: the form only learns that some are saved.
            'company' => $company === null ? null : [
                'name' => $company->name,
                'nip' => $company->nip,
                'address_line1' => $company->address_line1 ?? '',
                'address_line2' => $company->address_line2 ?? '',
                'email' => $company->email ?? '',
                'environment' => $company->environment->value,
                'auth_method' => $company->auth_method->value,
                'has_secrets' => $company->credentials !== null,
            ],
            'offline' => $company === null ? null : ['has' => $company->offline_certificate !== null, 'expires_at' => $company->offline_certificate_expires_at?->toIso8601String(), 'usable' => $company->canIssueOffline()],
            'notifications' => $company === null ? null : ['email' => $company->notify_email ?? '', 'offline' => $company->notify_offline, 'purchases' => $company->notify_purchases, 'rejected' => $company->notify_rejected, 'auto_reminders' => $company->auto_reminders, 'reminder_after_days' => $company->reminder_after_days],
            'defaults' => $company === null ? null : [
                'payment_days' => $company->default_payment_days === null ? '' : (string) $company->default_payment_days,
                'payment_method' => $company->default_payment_method === null ? '' : (string) $company->default_payment_method,
                'bank_account' => $company->default_bank_account ?? '',
                'notes' => $company->default_notes ?? '',
                'cash_accounting' => $company->default_cash_accounting,
            ],
            'paymentMethods' => array_map(fn (PaymentMethod $m): array => ['value' => (string) $m->value, 'label' => __(PaymentLabel::of($m))], PaymentMethod::cases()),
            'mailServer' => $company === null ? null : ($company->smtp === null ? null : [
                'host' => $company->smtp['host'], 'port' => $company->smtp['port'], 'encryption' => $company->smtp['encryption'],
                'username' => $company->smtp['username'] ?? '', 'has_password' => $company->smtp['password'] !== null,
                'from_address' => $company->smtp['from_address'], 'from_name' => $company->smtp['from_name'] ?? '',
            ]),
            'environments' => array_map(fn (KsefEnvironment $e): array => ['value' => $e->value, 'label' => $e->label()], KsefEnvironment::cases()),
            'methods' => array_map(fn (AuthMethod $m): array => ['value' => $m->value, 'label' => $m->label()], AuthMethod::cases()),
        ]);
    }

    /** The form for another company, next to the ones that exist. */
    public function create(): Response
    {
        return Inertia::render('Company', [
            'company' => null, 'creating' => true, 'offline' => null, 'notifications' => null, 'defaults' => null, 'mailServer' => null, 'paymentMethods' => [],
            'environments' => array_map(fn (KsefEnvironment $e): array => ['value' => $e->value, 'label' => $e->label()], KsefEnvironment::cases()),
            'methods' => array_map(fn (AuthMethod $m): array => ['value' => $m->value, 'label' => $m->label()], AuthMethod::cases()),
        ]);
    }

    /** Adds a company and works in it from now on. */
    public function store(CompanyRequest $request, SaveCompany $save, KsefGateway $gateway): RedirectResponse
    {
        $company = $save($request->validated());
        $request->session()->put('company_id', $company->id);

        return redirect()->route('company.edit')->with('report', ConnectionCheckController::present($gateway->check($company)));
    }

    /** Works in another of the companies from now on. */
    public function switch(Request $request): RedirectResponse
    {
        $data = $request->validate(['company_id' => ['required', 'integer', 'exists:companies,id']]);
        $request->session()->put('company_id', (int) $data['company_id']);

        return redirect()->route('dashboard');
    }

    public function update(CompanyRequest $request, SaveCompany $save, KsefGateway $gateway): RedirectResponse
    {
        $company = $save($request->validated(), Company::current());

        return redirect()->route('company.edit')->with('report', ConnectionCheckController::present($gateway->check($company)));
    }
}
