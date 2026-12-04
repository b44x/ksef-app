<?php

namespace App\Reports;

use App\Models\Company;
use B4x\Ksef\Support\Decimal;
use Carbon\CarbonImmutable;

/** What was spent in a period, by the category the owner gave each purchase invoice (gross, per currency, as the issuer wrote it). */
final class CostReport
{
    public function __construct(private readonly Company $company) {}

    /**
     * @return list<array{category: string|null, currency: string, count: int, gross: string}>
     */
    public function byCategory(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = [];
        $purchases = $this->company->receivedInvoices()->whereDate('issue_date', '>=', $from->toDateString())->whereDate('issue_date', '<=', $to->toDateString())->get(['category', 'currency', 'gross']);
        foreach ($purchases as $p) {
            $key = ($p->category ?? '')."\0".$p->currency;
            $rows[$key] ??= ['category' => $p->category, 'currency' => $p->currency, 'count' => 0, 'gross' => Decimal::zero()];
            $rows[$key]['count']++;
            $rows[$key]['gross'] = $rows[$key]['gross']->add(Decimal::of($p->gross));
        }
        usort($rows, static fn (array $a, array $b): int => $b['gross']->compare($a['gross']));

        return array_map(static fn (array $r): array => ['category' => $r['category'], 'currency' => $r['currency'], 'count' => $r['count'], 'gross' => $r['gross']->toString(2)], $rows);
    }
}
