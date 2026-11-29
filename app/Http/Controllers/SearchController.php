<?php

namespace App\Http\Controllers;

use App\Models\Company;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The quick search behind ⌘K: invoices, purchase invoices, contractors and products that match what was typed. */
class SearchController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $company = Company::current();
        $q = trim((string) $request->query('q', ''));
        if ($company === null || mb_strlen($q) < 2) {
            return response()->json(['results' => []]);
        }
        // "%" and "_" typed by the user are plain characters; "!" is the escape character (the usual backslash is not one everywhere).
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%';

        $invoices = $company->invoices()->with('contractor:id,name')
            ->where(fn ($w) => $w->whereRaw("number like ? escape '!'", [$like])
                ->orWhereHas('contractor', fn ($c) => $c->whereRaw("name like ? escape '!'", [$like])))
            ->orderByDesc('issue_date')->limit(6)->get()
            ->map(fn ($i): array => ['type' => 'invoice', 'title' => $i->number ?? __('Draft'), 'hint' => $i->contractor->name, 'url' => $i->isDraft() ? "/invoices/{$i->id}/edit" : "/invoices/{$i->id}"]);

        $purchases = $company->receivedInvoices()
            ->where(fn ($w) => $w->whereRaw("number like ? escape '!'", [$like])->orWhereRaw("seller_name like ? escape '!'", [$like])->orWhereRaw("seller_nip like ? escape '!'", [$like]))
            ->orderByDesc('issue_date')->limit(5)->get()
            ->map(fn ($i): array => ['type' => 'purchase', 'title' => (string) $i->number, 'hint' => $i->seller_name, 'url' => "/purchases/{$i->id}"]);

        $contractors = $company->contractors()
            ->where(fn ($w) => $w->whereRaw("name like ? escape '!'", [$like])->orWhereRaw("nip like ? escape '!'", [$like]))
            ->orderBy('name')->limit(5)->get()
            ->map(fn ($c): array => ['type' => 'contractor', 'title' => $c->name, 'hint' => (string) $c->nip, 'url' => '/contractors']);

        $products = $company->products()->whereRaw("name like ? escape '!'", [$like])->orderBy('name')->limit(4)->get()
            ->map(fn ($p): array => ['type' => 'product', 'title' => $p->name, 'hint' => $p->net_price.' '.$p->unit, 'url' => '/products']);

        return response()->json(['results' => [...$invoices, ...$purchases, ...$contractors, ...$products]]);
    }
}
