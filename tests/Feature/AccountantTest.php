<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Contractor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AccountantTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $accountant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['name' => 'Owner']);
        $this->accountant = User::factory()->create(['name' => 'Accountant']);
        $this->accountant->role = 'accountant';
        $this->accountant->save();
        Company::create(['name' => 'Seller', 'nip' => '5265877635', 'address_line1' => 'x', 'environment' => 'test', 'auth_method' => 'token', 'credentials' => ['token' => 't']]);
    }

    public function test_the_first_users_are_owners_and_the_role_is_shared_with_the_page(): void
    {
        $this->assertTrue($this->owner->isOwner());
        $this->actingAs($this->accountant)->get('/')->assertInertia(fn (Assert $page) => $page->where('auth.user.role', 'accountant'));
    }

    public function test_an_accountant_can_look_at_the_books_and_take_documents_away(): void
    {
        $this->actingAs($this->accountant);

        foreach (['/', '/invoices', '/purchases', '/reports', '/reports/sales.csv', '/contractors', '/products', '/series', '/recurring', '/audit', '/templates', '/search?q=ab'] as $url) {
            $this->get($url)->assertSuccessful();
        }
    }

    public function test_an_accountant_cannot_change_anything_nor_open_settings_or_secrets(): void
    {
        $this->actingAs($this->accountant);

        $this->get('/invoices/create')->assertForbidden();
        $this->get('/company')->assertForbidden();
        $this->get('/company/signin')->assertForbidden();
        $this->get('/backup')->assertForbidden();
        $this->get('/users')->assertForbidden();
        $this->get('/payments/import')->assertForbidden();
        $this->post('/contractors', ['name' => 'X', 'country' => 'PL', 'address_line1' => 'y'])->assertForbidden();
        $this->put('/company/mail-server', ['host' => 'h'])->assertForbidden();
        $this->post('/company/offline-certificate')->assertForbidden();
        $this->post('/users', ['name' => 'Evil', 'email' => 'e@e.test', 'role' => 'owner', 'password' => 'long-enough-password'])->assertForbidden();
        $this->assertSame(0, Contractor::query()->count());
        $this->assertSame(2, User::query()->count());
    }

    public function test_an_accountant_can_still_sign_out_switch_language_and_company(): void
    {
        $this->actingAs($this->accountant);

        $this->post('/locale', ['locale' => 'pl'])->assertSessionHasNoErrors();
        $this->post('/company/switch', ['company_id' => Company::query()->firstOrFail()->id])->assertRedirect('/');
        $this->post('/logout')->assertRedirect();
    }

    public function test_an_owner_manages_users_and_cannot_remove_the_last_owner_or_themselves(): void
    {
        $this->actingAs($this->owner);

        $this->post('/users', ['name' => 'Ola', 'email' => 'ola@biuro.test', 'role' => 'accountant', 'password' => 'a-long-password-1'])->assertSessionHasNoErrors();
        $ola = User::query()->where('email', 'ola@biuro.test')->firstOrFail();
        $this->assertSame('accountant', $ola->role);
        $this->assertTrue(password_verify('a-long-password-1', $ola->password));

        $this->post('/users', ['name' => 'Dup', 'email' => 'ola@biuro.test', 'role' => 'owner', 'password' => 'a-long-password-1'])->assertSessionHasErrors('email');
        $this->post('/users', ['name' => 'Weak', 'email' => 'w@biuro.test', 'role' => 'owner', 'password' => 'short'])->assertSessionHasErrors('password');
        $this->post('/users', ['name' => 'Odd', 'email' => 'o@biuro.test', 'role' => 'admin', 'password' => 'a-long-password-1'])->assertSessionHasErrors('role');

        $this->put("/users/{$ola->id}/password", ['password' => 'another-long-pass-2'])->assertSessionHasNoErrors();
        $this->assertTrue(password_verify('another-long-pass-2', (string) $ola->fresh()?->password));

        $this->delete("/users/{$this->owner->id}")->assertSessionHasErrors('users');
        $this->delete("/users/{$ola->id}")->assertSessionHasNoErrors();
        $this->assertNull(User::query()->find($ola->id));
        $this->get('/users')->assertInertia(fn (Assert $page) => $page->component('Users')->has('users', 2));

        $this->assertEqualsCanonicalizing(['user.created', 'user.password_changed', 'user.deleted'], AuditLog::query()->pluck('event')->all());
    }

    public function test_the_last_owner_cannot_be_deleted_by_another_owner_deleting_down_to_none(): void
    {
        $second = User::factory()->create();
        $this->actingAs($this->owner);
        $this->delete("/users/{$second->id}")->assertSessionHasNoErrors();   // two owners, one goes

        $this->accountant->role = 'owner';
        $this->accountant->save();
        $this->delete("/users/{$this->accountant->id}")->assertSessionHasNoErrors();   // still one owner left

        $this->assertSame(1, User::query()->where('role', 'owner')->count());
    }
}
