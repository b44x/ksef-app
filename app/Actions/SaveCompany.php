<?php

namespace App\Actions;

use App\Audit\Audit;
use App\Enums\AuthMethod;
use App\Enums\KsefEnvironment;
use App\Models\Company;

/**
 * Creates or updates the company from the validated form. A blank secret keeps the stored one, as long as the kind of
 * credentials has not changed; the form never receives the stored secrets.
 */
final class SaveCompany
{
    /**
     * @param  array<string, mixed>  $data  the validated form
     * @param  Company|null  $existing  the company being changed; null makes a new one
     */
    public function __invoke(array $data, ?Company $existing = null): Company
    {
        $company = $existing ?? new Company;
        $method = AuthMethod::from($data['auth_method']);
        $environment = KsefEnvironment::from($data['environment']);
        // A login belongs to one environment, one NIP and one way of signing in: change any and the old one is of no use.
        $loginChanged = $company->exists && ($company->auth_method !== $method || $company->environment !== $environment || $company->nip !== $data['nip']);

        $company->fill([
            'name' => $data['name'],
            'nip' => $data['nip'],
            'address_line1' => $data['address_line1'],
            'address_line2' => $data['address_line2'] ?? null,
            'email' => $data['email'] ?? null,
            'environment' => $environment,
            'auth_method' => $method,
            'credentials' => $this->credentials($company, $method, $data),
        ])->save();

        Audit::record('company.saved', $company->id, $company->name, ['environment' => $environment->value, 'auth_method' => $method->value, 'login_changed' => $loginChanged]);

        if ($loginChanged) {
            $company->tokens()->delete();
        }

        return $company;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string>|null
     */
    private function credentials(Company $company, AuthMethod $method, array $data): ?array
    {
        if ($method === AuthMethod::Manual) {
            return null;
        }

        $token = trim((string) ($data['token'] ?? ''));
        $certificate = trim((string) ($data['certificate'] ?? ''));
        $privateKey = trim((string) ($data['private_key'] ?? ''));

        if (self::keeps($company, $method) && $token === '' && $certificate === '' && $privateKey === '') {
            return $company->credentials;
        }

        if ($method === AuthMethod::Token) {
            return ['token' => $token];
        }

        return array_filter([
            'certificate' => $certificate,
            'private_key' => $privateKey,
            'passphrase' => (string) ($data['passphrase'] ?? ''),
        ], static fn (string $v): bool => $v !== '');
    }

    /** True when the company already has this kind of credentials stored, so blank secret fields are fine. */
    public static function keeps(?Company $company, ?AuthMethod $method): bool
    {
        return $company !== null && $company->exists && $company->auth_method === $method && $company->credentials !== null;
    }
}
