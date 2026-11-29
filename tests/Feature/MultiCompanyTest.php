<?php

namespace Tests\Feature;

use App\Ksef\KsefGateway;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeGateway;
use Tests\TestCase;

class MultiCompanyTest extends TestCase
{
    use RefreshDatabase;

    private Company $first;

    private Company $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        $this->app->instance(KsefGateway::class, new FakeGateway);
        $this->first = Company::create(['name' => 'Alfa sp. z o.o.', 'nip' => '5265877635', 'address_line1' => 'a', 'environment' => 'test', 'auth_method' => 'token', 'credentials' => ['token' => 't']]);
        $this->second = Company::create(['name' => 'Beta sp. z o.o.', 'nip' => '7762811692', 'address_line1' => 'b', 'environment' => 'test', 'auth_method' => 'token', 'credentials' => ['token' => 't']]);
        $this->first->contractors()->create(['name' => 'Klient Alfy', 'nip' => '5260250995', 'country' => 'PL', 'address_line1' => 'x']);
        $this->second->contractors()->create(['name' => 'Klient Bety', 'nip' => '2472557490', 'country' => 'PL', 'address_line1' => 'y']);
    }

    /**
     * @return list<string>
     */
    private function contractorNames(): array
    {
        return array_column($this->get('/contractors')->viewData('page')['props']['contractors'], 'name');
    }

    public function test_the_first_company_is_used_until_another_is_picked_and_each_sees_only_its_own_data(): void
    {
        $this->assertSame(['Klient Alfy'], $this->contractorNames());

        $this->post('/company/switch', ['company_id' => $this->second->id])->assertRedirect('/');
        $this->assertSame(['Klient Bety'], $this->contractorNames());
        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('company.name', 'Beta sp. z o.o.')->has('companies', 2));

        $this->post('/company/switch', ['company_id' => $this->first->id]);
        $this->assertSame(['Klient Alfy'], $this->contractorNames());
    }

    public function test_a_record_of_the_other_company_is_out_of_reach_while_working_in_this_one(): void
    {
        $theirs = $this->second->contractors()->firstOrFail();
        $this->put("/contractors/{$theirs->id}", ['name' => 'Hacked', 'country' => 'PL', 'address_line1' => 'z'])->assertNotFound();

        $this->post('/company/switch', ['company_id' => $this->second->id]);
        $this->put("/contractors/{$theirs->id}", ['name' => 'Renamed', 'country' => 'PL', 'address_line1' => 'z'])->assertSessionHasNoErrors();
        $this->assertSame('Renamed', $theirs->fresh()->name);
    }

    public function test_switching_to_a_company_that_does_not_exist_is_refused_and_a_removed_one_falls_back(): void
    {
        $this->post('/company/switch', ['company_id' => 9999])->assertSessionHasErrors('company_id');

        $this->post('/company/switch', ['company_id' => $this->second->id]);
        $this->second->delete();
        $this->assertSame(['Klient Alfy'], $this->contractorNames(), 'The first one takes over.');
    }

    public function test_a_company_is_added_and_worked_in_and_its_nip_must_be_new(): void
    {
        $form = ['name' => 'Gamma', 'nip' => '2472557490', 'address_line1' => 'ul. Nowa 1', 'environment' => 'test', 'auth_method' => 'token', 'token' => 'secret-token'];

        $this->get('/company/new')->assertInertia(fn (Assert $page) => $page->component('Company')->where('creating', true)->where('company', null));
        $this->post('/company/new', $form)->assertRedirect('/company');

        $gamma = Company::query()->where('nip', '2472557490')->firstOrFail();
        $this->assertSame(3, Company::query()->count());
        $this->get('/company')->assertInertia(fn (Assert $page) => $page->where('company.nip', '2472557490'));
        $this->assertSame('secret-token', $gamma->credentials['token']);
        $this->assertSame('Alfa sp. z o.o.', $this->first->fresh()->name, 'The others are untouched.');

        $this->post('/company/new', ['name' => 'Again'] + $form)->assertSessionHasErrors('nip');
    }

    public function test_changing_the_company_in_use_changes_only_that_one(): void
    {
        $this->post('/company/switch', ['company_id' => $this->second->id]);

        $this->put('/company', ['name' => 'Beta Nowa', 'nip' => '7762811692', 'address_line1' => 'b', 'environment' => 'test', 'auth_method' => 'token', 'token' => ''])->assertSessionHasNoErrors();

        $this->assertSame('Beta Nowa', $this->second->fresh()->name);
        $this->assertSame('Alfa sp. z o.o.', $this->first->fresh()->name);
    }
}
