<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Company;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The audit log: what happened to the books and the settings, newest first. */
class AuditController extends Controller
{
    public function index(Request $request): Response|RedirectResponse
    {
        $company = Company::current();
        if ($company === null) {
            return redirect()->route('company.edit');
        }
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'event' => ['nullable', 'string', 'max:64']]);

        $logs = AuditLog::query()->where('company_id', $company->id)
            ->when($filters['event'] ?? null, fn ($q, string $e) => $q->where('event', 'like', str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $e).'%'))
            ->when($filters['q'] ?? null, fn ($q, string $text) => $q->whereRaw("subject like ? escape '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text).'%']))
            ->orderByDesc('id')->paginate(40)->withQueryString();

        return Inertia::render('Audit', [
            'logs' => $logs->through(fn (AuditLog $l): array => [
                'id' => $l->id, 'at' => $l->created_at->toIso8601String(), 'user' => $l->user_name, 'event' => $l->event, 'subject' => $l->subject, 'context' => $l->context ?? [],
            ]),
            'filters' => ['q' => $filters['q'] ?? '', 'event' => $filters['event'] ?? ''],
        ]);
    }
}
