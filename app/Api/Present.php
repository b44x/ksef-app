<?php

namespace App\Api;

use App\Invoicing\SdkInvoiceFactory;
use App\Models\Contractor;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ReceivedInvoice;

/** What the API says about things: plain, stable field names, money as strings with two decimals. */
final class Present
{
    /**
     * @return array<string, mixed>
     */
    public static function invoice(Invoice $i, bool $detail = false): array
    {
        $row = [
            'id' => $i->id,
            'number' => $i->number,
            'kind' => $i->kind,
            'status' => $i->status->value,
            'issue_date' => $i->issue_date->toDateString(),
            'sale_date' => $i->sale_date?->toDateString(),
            'due_date' => $i->due_date?->toDateString(),
            'currency' => $i->currency,
            'net' => $i->net_total,
            'vat' => $i->vat_total,
            'gross' => $i->gross_total,
            'paid' => $i->isDraft() ? null : $i->paidAmount()->toString(2),
            'outstanding' => $i->isSale() ? $i->outstanding()->toString(2) : null,
            'ksef_number' => $i->ksef_number,
            'buyer' => ['id' => $i->contractor_id, 'name' => $i->contractor->name, 'nip' => $i->contractor->nip],
        ];
        if ($detail) {
            $row['lines'] = $i->lines->map(fn ($l): array => [
                'name' => $l->name, 'unit' => $l->unit, 'quantity' => SdkInvoiceFactory::trim($l->quantity),
                'unit_net_price' => SdkInvoiceFactory::trim($l->unit_net_price), 'vat_rate' => $l->vat_rate, 'gtu' => $l->gtu,
            ])->all();
            $row['payments'] = $i->payments->map(fn ($p): array => ['amount' => $p->amount, 'paid_on' => $p->paid_on->toDateString(), 'note' => $p->note])->all();
            $row['notes'] = $i->notes;
            $row['exchange_rate'] = $i->exchange_rate;
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    public static function contractor(Contractor $c): array
    {
        return $c->only(['id', 'name', 'nip', 'country', 'address_line1', 'address_line2', 'email']);
    }

    /**
     * @return array<string, mixed>
     */
    public static function product(Product $p): array
    {
        return $p->only(['id', 'name', 'unit', 'net_price', 'vat_rate', 'gtu']);
    }

    /**
     * @return array<string, mixed>
     */
    public static function purchase(ReceivedInvoice $r): array
    {
        return [
            'id' => $r->id, 'ksef_number' => $r->ksef_number, 'number' => $r->number, 'type' => $r->type, 'issue_date' => $r->issue_date->toDateString(),
            'seller' => ['name' => $r->seller_name, 'nip' => $r->seller_nip], 'currency' => $r->currency, 'gross' => $r->gross,
            'due_date' => $r->due_date?->toDateString(), 'paid_on' => $r->paid_on?->toDateString(),
        ];
    }
}
