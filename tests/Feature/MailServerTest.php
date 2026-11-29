<?php

namespace Tests\Feature;

use App\Mail\CompanyMailer;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MailServerTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        $this->company = Company::create(['name' => 'Seller', 'nip' => '5265877635', 'environment' => 'test', 'auth_method' => 'token', 'credentials' => ['token' => 't']]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return $overrides + ['host' => 'smtp.example.com', 'port' => '587', 'encryption' => 'tls', 'username' => 'faktury', 'password' => 's3cret', 'from_address' => 'faktury@seller.example', 'from_name' => ''];
    }

    public function test_the_server_is_saved_encrypted_and_the_password_never_comes_back(): void
    {
        $this->put('/company/mail-server', $this->payload())->assertSessionHasNoErrors();

        $row = (string) DB::table('companies')->value('smtp');
        $this->assertStringNotContainsString('s3cret', $row, 'The password is encrypted in the database.');
        $this->assertSame('s3cret', $this->company->fresh()->smtp['password']);

        $this->get('/company')->assertInertia(fn (Assert $page) => $page
            ->where('mailServer.host', 'smtp.example.com')
            ->where('mailServer.has_password', true)
            ->missing('mailServer.password'));
    }

    public function test_a_blank_password_keeps_the_stored_one_only_for_the_same_server_and_login(): void
    {
        $this->put('/company/mail-server', $this->payload());

        $this->put('/company/mail-server', $this->payload(['password' => '', 'port' => '2525']));
        $this->assertSame('s3cret', $this->company->fresh()->smtp['password']);

        $this->put('/company/mail-server', $this->payload(['password' => '', 'host' => 'other.example.com']));
        $this->assertNull($this->company->fresh()->smtp['password'], 'Another server does not get the old password.');
    }

    public function test_bad_input_is_refused_and_the_server_can_be_removed(): void
    {
        $this->put('/company/mail-server', $this->payload(['host' => 'bad host;']))->assertSessionHasErrors('host');
        $this->put('/company/mail-server', $this->payload(['port' => '70000']))->assertSessionHasErrors('port');
        $this->put('/company/mail-server', $this->payload(['encryption' => 'magic']))->assertSessionHasErrors('encryption');
        $this->put('/company/mail-server', $this->payload(['from_address' => 'nope']))->assertSessionHasErrors('from_address');

        $this->put('/company/mail-server', $this->payload());
        $this->put('/company/mail-server', ['remove' => true]);
        $this->assertNull($this->company->fresh()->smtp);
    }

    public function test_the_transport_config_follows_the_encryption_choice(): void
    {
        $base = ['host' => 'h', 'port' => 465, 'username' => 'u', 'password' => 'p', 'from_address' => 'a@b.c', 'from_name' => null];

        $this->assertSame('smtps', CompanyMailer::config($base + ['encryption' => 'ssl'])['scheme']);
        $this->assertSame('smtp', CompanyMailer::config($base + ['encryption' => 'tls'])['scheme']);
        $this->assertFalse(CompanyMailer::config($base + ['encryption' => 'none'])['auto_tls']);
    }

    public function test_without_a_server_the_environment_mailer_is_used_and_with_one_a_failure_is_reported(): void
    {
        Mail::fake();
        $this->assertSame(Mail::getFacadeRoot(), CompanyMailer::for($this->company), 'No server set: the default mailer.');

        Mail::swap(app('mail.manager'));
        $this->company->forceFill(['smtp' => ['host' => '127.0.0.1', 'port' => 1, 'encryption' => 'none', 'username' => null, 'password' => null, 'from_address' => 'a@b.c', 'from_name' => null]])->save();
        $this->company->forceFill(['notify_email' => 'owner@example.test'])->save();

        $this->post('/company/notifications/test')->assertSessionHasErrors('notify');
    }
}
