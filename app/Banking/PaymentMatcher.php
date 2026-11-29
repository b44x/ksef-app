<?php

namespace App\Banking;

use App\Models\Company;
use App\Models\Invoice;
use B4x\Ksef\Support\Decimal;

/**
 * Suggests which unpaid invoice a payment on a statement belongs to. A suggestion is only ever a suggestion: it is shown
 * to a person, who confirms it. "high": the amount is what is left to pay and the title has the invoice number (or the
 * payer's name matches the buyer's); "medium": the amount fits exactly one unpaid invoice and nothing else says otherwise.
 */
final class PaymentMatcher
{
    /**
     * @param  list<array{line: int, date: string, amount: string, title: string, counterparty: string}>  $payments
     * @return list<array{line: int, date: string, amount: string, title: string, counterparty: string, match: array{invoice_id: int, number: string, buyer: string, outstanding: string, confidence: string}|null}>
     */
    public function suggest(Company $company, array $payments): array
    {
        $open = $company->invoices()->with('contractor:id,name')->withSum('payments', 'amount')
            ->whereIn('status', ['issued', 'sending', 'accepted'])->where('kind', '!=', 'proforma')->where('currency', 'PLN')->whereNotNull('gross_total')->get()
            ->filter(fn (Invoice $i): bool => ! $i->outstanding()->isZero())->values();

        $taken = [];
        $out = [];
        foreach ($payments as $p) {
            $out[] = $p + ['match' => $this->best($open->all(), $p, $taken)];
            if (end($out)['match'] !== null) {
                $taken[] = end($out)['match']['invoice_id'];
            }
        }

        return $out;
    }

    /**
     * @param  list<Invoice>  $open
     * @param  array{line: int, date: string, amount: string, title: string, counterparty: string}  $p
     * @param  list<int>  $taken  invoices already matched by an earlier line
     * @return array{invoice_id: int, number: string, buyer: string, outstanding: string, confidence: string}|null
     */
    private function best(array $open, array $p, array $taken): ?array
    {
        $amount = Decimal::of($p['amount']);
        $title = self::normalise($p['title']);
        $payer = self::normalise($p['counterparty']);
        $candidates = [];

        foreach ($open as $invoice) {
            if (in_array($invoice->id, $taken, true)) {
                continue;
            }
            $left = $invoice->outstanding();
            $number = self::normalise((string) $invoice->number);
            $score = 0;
            $score += $number !== '' && str_contains($title, $number) ? 4 : 0;
            $score += $amount->equals($left) ? 2 : 0;
            $buyer = self::normalise($invoice->contractor->name);
            $score += $buyer !== '' && $payer !== '' && (str_contains($payer, $buyer) || str_contains($buyer, $payer)) ? 1 : 0;
            // A payment above what is left cannot be this invoice's; below it is a part payment, which is possible when the number is in the title.
            if ($amount->compare($left) > 0) {
                continue;
            }
            if ($score > 0) {
                $candidates[] = [$score, $invoice, $left];
            }
        }
        if ($candidates === []) {
            return null;
        }
        usort($candidates, fn (array $a, array $b): int => $b[0] <=> $a[0]);
        [$score, $invoice, $left] = $candidates[0];
        $tie = isset($candidates[1]) && $candidates[1][0] === $score;
        $strong = $score >= 3;   // the number is in the title, or the amount and the payer both fit
        if (! $strong && ($score < 2 || $tie)) {
            return null; // only the payer's name fits, or several invoices fit the amount equally: a person must choose
        }

        return ['invoice_id' => $invoice->id, 'number' => (string) $invoice->number, 'buyer' => $invoice->contractor->name, 'outstanding' => $left->toString(2), 'confidence' => $strong ? 'high' : 'medium'];
    }

    /** Lower case, no diacritics, only letters and digits: so "FV/001/2026" is found in "Zapłata za FV 001-2026". */
    private static function normalise(string $text): string
    {
        $text = mb_strtolower($text);
        $text = strtr($text, ['ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z']);

        return (string) preg_replace('/[^a-z0-9]+/', '', $text);
    }
}
