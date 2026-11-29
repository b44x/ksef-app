<?php

namespace App\Invoicing;

use App\Enums\InvoiceStatus;
use App\Models\Company;
use App\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;

/**
 * The invoice list: which invoices a filter means, and how many each filter has. All in the database, so a thousand
 * invoices cost the same as ten. The same definitions are used for the counts and for the rows.
 */
final class InvoiceList
{
    public const FILTERS = ['all', 'draft', 'unpaid', 'overdue', 'paid', 'problems', 'proforma'];

    private const SOLD = [InvoiceStatus::Issued, InvoiceStatus::Sending, InvoiceStatus::Accepted];

    /** What has been paid, as a subquery: the same figure on every database. */
    private const PAID = '(select coalesce(sum(amount), 0) from payments where payments.invoice_id = invoices.id)';

    /**
     * @return Builder<Invoice>
     */
    public static function query(Company $company, string $filter, ?string $search = null): Builder
    {
        $query = $company->invoices()->getQuery();
        // "%" and "_" typed by the user are plain characters; "!" is the escape character (a backslash is not one everywhere).
        $like = $search === null || $search === '' ? null : '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';

        $query->when($like !== null, fn (Builder $q) => $q->where(fn (Builder $w) => $w
            ->whereRaw("number like ? escape '!'", [$like])
            ->orWhereHas('contractor', fn (Builder $c) => $c->whereRaw("name like ? escape '!'", [$like]))));

        return match ($filter) {
            'draft' => $query->where('status', InvoiceStatus::Draft),
            'proforma' => $query->where('kind', 'proforma'),
            'unpaid' => self::owed($query),
            'overdue' => self::owed($query)->whereNotNull('due_date')->whereDate('due_date', '<', now()->toDateString()),
            'paid' => $query->whereIn('status', self::SOLD)->where('kind', '!=', 'proforma')->whereNotNull('gross_total')->whereRaw('gross_total <= '.self::PAID),
            'problems' => $query->where(fn (Builder $w) => $w->where('status', InvoiceStatus::Rejected)
                ->orWhere(fn (Builder $o) => $o->where('status', InvoiceStatus::Issued)->whereNotNull('offline_mode'))),
            default => $query,
        };
    }

    /**
     * How many invoices each filter has (for the tabs), for the same search.
     *
     * @return array<string, int>
     */
    public static function counts(Company $company, ?string $search = null): array
    {
        $counts = [];
        foreach (self::FILTERS as $filter) {
            $counts[$filter] = self::query($company, $filter, $search)->count();
        }

        return $counts;
    }

    /**
     * Sales that are still owed money.
     *
     * @param  Builder<Invoice>  $query
     * @return Builder<Invoice>
     */
    private static function owed(Builder $query): Builder
    {
        return $query->whereIn('status', self::SOLD)->where('kind', '!=', 'proforma')->whereNotNull('gross_total')->whereRaw('gross_total > '.self::PAID);
    }
}
