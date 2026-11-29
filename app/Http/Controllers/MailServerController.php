<?php

namespace App\Http\Controllers;

use App\Models\Company;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The mail server the application sends invoices and summaries through. The password is never sent back to the browser. */
class MailServerController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $company = Company::current();
        abort_if($company === null, 404);

        if ($request->boolean('remove')) {
            $company->forceFill(['smtp' => null])->save();

            return back()->with('status', __('The mail server was removed; the one from the environment is used.'));
        }

        $data = $request->validate([
            'host' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'encryption' => ['required', Rule::in(['tls', 'ssl', 'none'])],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:255'],
            'from_address' => ['required', 'email', 'max:255'],
            'from_name' => ['nullable', 'string', 'max:255'],
        ]);

        // A blank password keeps the stored one, as long as the server and the login are the same.
        $previous = $company->smtp;
        $password = $data['password'] ?? null;
        if (($password === null || $password === '') && $previous !== null && $previous['host'] === $data['host'] && $previous['username'] === ($data['username'] ?? null)) {
            $password = $previous['password'];
        }

        $company->forceFill(['smtp' => [
            'host' => $data['host'],
            'port' => (int) $data['port'],
            'encryption' => $data['encryption'],
            'username' => ($data['username'] ?? '') === '' ? null : $data['username'],
            'password' => $password === '' ? null : $password,
            'from_address' => $data['from_address'],
            'from_name' => ($data['from_name'] ?? '') === '' ? null : $data['from_name'],
        ]])->save();

        return back()->with('status', __('The mail server was saved.'));
    }
}
