<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An accountant looks at the books and takes documents away; nothing else. This is an allow-list of routes, not a
 * deny-list, so a page added later is closed to accountants until someone decides they may see it.
 */
class ReadOnlyForAccountants
{
    /** What an accountant may open or do. */
    private const ALLOWED = [
        'dashboard', 'invoices.index', 'invoices.show', 'invoices.pdf', 'invoices.xml', 'invoices.upo-pdf',
        'purchases.index', 'purchases.show', 'purchases.pdf', 'purchases.xml',
        'reports.show', 'reports.register', 'reports.package', 'contractors.index', 'products.index', 'series.index',
        'recurring.index', 'audit.index', 'templates.index', 'search',
        'locale', 'logout', 'company.switch',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user instanceof User && ! $user->isOwner() && ! in_array($request->route()?->getName(), self::ALLOWED, true)) {
            abort(403, __('Your account can look at the books but not change them.'));
        }

        return $next($request);
    }
}
