<?php

namespace App\Http\Controllers;

use App\Audit\Audit;
use App\Jobs\DeliverWebhookJob;
use App\Models\ApiToken;
use App\Models\Company;
use App\Models\Webhook;
use App\Webhooks\UrlGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** API tokens and webhooks of the company in use. Owners only (an accountant is not let in by the route allow-list). */
class IntegrationsController extends Controller
{
    public function index(Request $request): Response|RedirectResponse
    {
        $company = Company::current();
        if ($company === null) {
            return redirect()->route('company.edit');
        }

        return Inertia::render('Integrations', [
            'tokens' => ApiToken::query()->where('company_id', $company->id)->orderByDesc('id')->get()->map(fn (ApiToken $t): array => [
                'id' => $t->id, 'name' => $t->name, 'prefix' => $t->prefix, 'can_write' => $t->can_write, 'last_used_at' => $t->last_used_at?->toIso8601String(), 'created_at' => $t->created_at?->toIso8601String(),
            ])->all(),
            // The plain token is shown once, right after it was made.
            'newToken' => $request->session()->get('new_token'),
            'webhooks' => Webhook::query()->where('company_id', $company->id)->orderByDesc('id')->get()->map(fn (Webhook $w): array => [
                'id' => $w->id, 'url' => $w->url, 'events' => $w->events, 'active' => $w->active, 'last_delivery_at' => $w->last_delivery_at?->toIso8601String(),
                'last_status' => $w->last_status, 'last_error' => $w->last_error,
            ])->all(),
            'events' => Webhook::EVENTS,
            'apiBase' => url('/api/v1'),
        ]);
    }

    public function storeToken(Request $request): RedirectResponse
    {
        $company = Company::current();
        abort_if($company === null, 404);
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'can_write' => ['sometimes', 'boolean']]);

        ['plain' => $plain] = ApiToken::issue($company, $data['name'], (bool) ($data['can_write'] ?? false));
        Audit::record('api_token.created', $company->id, $data['name'].(($data['can_write'] ?? false) ? ' (may create drafts)' : ''));

        return back()->with('new_token', $plain);
    }

    public function destroyToken(ApiToken $token): RedirectResponse
    {
        abort_unless($token->company_id === Company::current()?->id, 404);
        Audit::record('api_token.revoked', $token->company_id, $token->name);
        $token->delete();

        return back()->with('status', __('Deleted.'));
    }

    public function storeWebhook(Request $request, UrlGuard $guard): RedirectResponse
    {
        $company = Company::current();
        abort_if($company === null, 404);
        $data = $request->validate([
            'url' => ['required', 'string', 'max:500'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => [Rule::in(Webhook::EVENTS)],
        ]);
        if (($problem = $guard->problem($data['url'])) !== null) {
            return back()->withErrors(['url' => $problem]);
        }

        $hook = new Webhook(['url' => $data['url'], 'events' => array_values($data['events']), 'secret' => 'whsec_'.Str::random(32), 'active' => true]);
        $hook->company_id = $company->id;
        $hook->save();
        Audit::record('webhook.created', $company->id, $data['url']);

        // The secret is shown once, like a token: the receiver needs it to check signatures.
        return back()->with('new_token', $hook->secret)->with('status', __('The webhook was added. Copy its secret now: it is shown once.'));
    }

    public function testWebhook(Webhook $webhook): RedirectResponse
    {
        abort_unless($webhook->company_id === Company::current()?->id, 404);
        DeliverWebhookJob::dispatch($webhook->id, (string) Str::uuid(), 'ping', ['message' => 'This is a test from KSeF App.']);

        return back()->with('status', __('A test message was queued.'));
    }

    public function destroyWebhook(Webhook $webhook): RedirectResponse
    {
        abort_unless($webhook->company_id === Company::current()?->id, 404);
        Audit::record('webhook.deleted', $webhook->company_id, $webhook->url);
        $webhook->delete();

        return back()->with('status', __('Deleted.'));
    }
}
