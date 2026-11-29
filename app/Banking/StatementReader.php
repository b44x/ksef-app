<?php

namespace App\Banking;

use App\Import\CsvTable;
use B4x\Ksef\Support\Decimal;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Reads the money that came in from a bank statement saved as CSV (what Polish banks export): date, amount, title and
 * the name of the payer, found by their column names in Polish or English. Only credits (money received) are returned.
 */
final class StatementReader
{
    private const ALIASES = [
        'date' => ['date', 'data', 'data ksiegowania', 'data operacji', 'data waluty', 'booking date', 'data transakcji'],
        'amount' => ['amount', 'kwota', 'kwota operacji', 'kwota transakcji', 'wartosc', 'uznanie', 'wplyw'],
        'title' => ['title', 'tytul', 'tytul operacji', 'tytul przelewu', 'opis', 'opis operacji', 'description', 'szczegoly'],
        'counterparty' => ['counterparty', 'nadawca', 'nazwa nadawcy', 'kontrahent', 'dane kontrahenta', 'nazwa kontrahenta', 'sender', 'zleceniodawca'],
    ];

    /**
     * @return list<array{line: int, date: string, amount: string, title: string, counterparty: string}>
     *
     * @throws InvalidArgumentException when the file is not a statement this reader understands
     */
    public static function read(string $path): array
    {
        $rows = [];
        foreach (CsvTable::read($path, self::ALIASES, 5000) as ['line' => $line, 'values' => $v]) {
            $amount = self::amount($v['amount']);
            $date = self::date($v['date']);
            if ($amount === null || $date === null || ! $amount->isPositive()) {
                continue; // a debit, a header-like line, or something that is not a transaction
            }
            $rows[] = ['line' => $line, 'date' => $date, 'amount' => $amount->toString(2), 'title' => $v['title'], 'counterparty' => $v['counterparty']];
        }

        if ($rows === []) {
            throw new InvalidArgumentException(__('No incoming payments were found. The file needs columns for the date and the amount.'));
        }

        return $rows;
    }

    /** "1 234,56", "1234.56", "+1.234,56 PLN", "-50,00" → Decimal; null when it is not a number. */
    public static function amount(string $text): ?Decimal
    {
        $t = trim(str_ireplace(['PLN', 'zł', "\u{a0}", ' '], '', $text));
        if ($t === '' || preg_match('/^[+-]?[\d.,]+$/', $t) !== 1) {
            return null;
        }
        // The last separator is the decimal one; the other one groups thousands.
        $comma = strrpos($t, ',');
        $dot = strrpos($t, '.');
        $decimal = $comma !== false && ($dot === false || $comma > $dot) ? ',' : ($dot !== false ? '.' : null);
        if ($decimal !== null) {
            $group = $decimal === ',' ? '.' : ',';
            $t = str_replace($group, '', $t);
            $t = str_replace($decimal, '.', $t);
        }
        $negative = str_starts_with($t, '-');
        $t = ltrim($t, '+-');
        if (preg_match('/^\d+(\.\d{1,2})?$/', $t) !== 1) {
            return null;
        }
        $value = Decimal::of($t)->roundTo(2);

        return $negative ? $value->negate() : $value;
    }

    /** "2026-12-01", "01.12.2026", "01-12-2026", "01/12/2026" → "2026-12-01"; null when it is not a date. */
    public static function date(string $text): ?string
    {
        $t = trim($text);
        foreach (['Y-m-d', 'd.m.Y', 'd-m-Y', 'd/m/Y', 'Ymd'] as $format) {
            try {
                $date = CarbonImmutable::createFromFormat('!'.$format, $t);
            } catch (InvalidArgumentException) {
                continue; // not in this format
            }
            // 30.02.2026 has the shape of a date and is not one: Carbon would roll it over into March.
            if ($date?->format($format) === $t) {
                return $date->toDateString();
            }
        }

        return null;
    }
}
