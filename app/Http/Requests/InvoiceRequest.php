<?php

namespace App\Http\Requests;

use App\Invoicing\Currencies;
use App\Models\Company;
use B4x\Ksef\Invoice\Gtu;
use B4x\Ksef\Invoice\PaymentMethod;
use B4x\Ksef\Invoice\VatRate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $company = Company::current()?->id;

        return [
            'contractor_id' => ['required', Rule::exists('contractors', 'id')->where('company_id', $company)],
            'numbering_series_id' => ['required', Rule::exists('numbering_series', 'id')->where('company_id', $company)],
            'issue_date' => ['required', 'date_format:Y-m-d'],
            'split_payment' => ['sometimes', 'boolean'],
            'cash_accounting' => ['sometimes', 'boolean'],
            'exemption_basis' => ['nullable', 'string', 'max:256'],
            'kind' => ['sometimes', Rule::in(['vat', 'proforma', 'advance', 'settlement'])],
            'advance_amount' => ['nullable', 'numeric', 'gt:0', 'max:999999999999', 'decimal:0,2'],
            'advance_rate' => ['nullable', Rule::enum(VatRate::class)],
            'advance_paid_on' => ['nullable', 'date_format:Y-m-d'],
            'advance_ids' => ['sometimes', 'array', 'max:50'],
            'advance_ids.*' => ['integer', Rule::exists('invoices', 'id')->where('company_id', $company)->where('kind', 'advance')],
            'currency' => ['sometimes', Rule::in(Currencies::CODES)],
            'exchange_rate' => [Rule::requiredIf(fn () => $this->input('currency', 'PLN') !== 'PLN'), 'nullable', 'numeric', 'gt:0', 'decimal:0,6', 'max:9999999'],
            'exchange_rate_date' => ['nullable', 'date_format:Y-m-d'],
            'sale_date' => ['nullable', 'date_format:Y-m-d'],
            'due_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:issue_date'],
            'payment_method' => ['nullable', Rule::in(array_map(static fn (PaymentMethod $m): int => $m->value, PaymentMethod::cases()))],
            'bank_account' => ['nullable', 'string', 'min:10', 'max:34'],
            'notes' => ['nullable', 'string', 'max:3500'],
            'correction_reason' => [Rule::requiredIf(fn () => $this->route('invoice')?->isCorrection() === true), 'nullable', 'string', 'max:500'],
            'correction_type' => ['nullable', Rule::in([1, 2, 3])],
            'invoice_template_id' => ['nullable', Rule::exists('invoice_templates', 'id')->where('company_id', $company)],
            'lines' => ['required', 'array', 'min:1', 'max:1000'],
            ...self::lineRules('lines.*.'),
        ];
    }

    /**
     * The rules of one invoice line; the live totals use the same ones, so they cannot drift apart.
     *
     * @return array<string, mixed>
     */
    public static function lineRules(string $prefix): array
    {
        return [
            $prefix.'name' => ['required', 'string', 'max:512'],
            $prefix.'unit' => ['nullable', 'string', 'max:20'],
            $prefix.'quantity' => ['required', 'numeric', 'gt:0', 'max:999999999999', 'decimal:0,6'],
            $prefix.'unit_net_price' => ['required', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,8'],
            $prefix.'vat_rate' => ['required', Rule::enum(VatRate::class)],
            $prefix.'gtu' => ['nullable', Rule::enum(Gtu::class)],
            $prefix.'product_id' => ['nullable', 'integer'],
        ];
    }

    protected function prepareForValidation(): void
    {
        // A złoty invoice has no exchange rate, whatever the form still holds from a currency tried before.
        if ($this->input('currency', 'PLN') === 'PLN') {
            $this->merge(['exchange_rate' => null, 'exchange_rate_date' => null]);
        }

        // Empty form fields arrive as empty strings; for dates and the optional text they mean "not given".
        $this->merge(array_map(
            static fn (mixed $v): mixed => $v === '' ? null : $v,
            $this->only(['sale_date', 'due_date', 'payment_method', 'bank_account', 'notes', 'invoice_template_id', 'correction_reason', 'correction_type', 'exchange_rate', 'exchange_rate_date', 'exemption_basis', 'advance_amount', 'advance_rate', 'advance_paid_on']),
        ));
    }
}
