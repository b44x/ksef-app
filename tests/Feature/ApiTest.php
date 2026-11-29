<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Seller', 'nip' => '5265877635', 'environment' => 'test', 'auth_method' => 'manual']);
        $this->token = ApiToken::issue($this->company, 'Test')['plain'];
        $buyer = $this->company->contractors()->create(['name' => 'Acme', 'nip' => '7762811692', 'country' => 'PL', 'address_line1' => 'x']);
        $series = $this->company->numberingSeries()->create(['name' => 'S', 'format' => 'FV/{NNN}', 'reset' => 'never']);
        $this->company->products()->create(['name' => 'Konsultacje', 'unit' => 'godz.', 'net_price' => '180.00', 'vat_rate' => '23']);
        $invoice = $this->company->invoices()->create(['contractor_id' => $buyer->id, 'numbering_series_id' => $series->id, 'issue_date' => '2026-12-01', 'due_date' => '2026-12-15']);
        $invoice->lines()->create(['position' => 1, 'name' => 'Usługa', 'unit' => 'szt.', 'quantity' => '1', 'unit_net_price' => '100', 'vat_rate' => '23']);
        $invoice->forceFill(['number' => 'FV/001', 'status' => 'accepted', 'ksef_number' => 'K-1', 'net_total' => '100.00', 'vat_total' => '23.00', 'gross_total' => '123.00'])->save();
    }

    /**
     * @return array<string, string>
     */
    private function auth(?string $token = null): array
    {
        return ['Authorization' => 'Bearer '.($token ?? $this->token)];
    }

    public function test_it_needs_a_valid_token_and_only_the_hash_is_stored(): void
    {
        $this->getJson('/api/v1/invoices')->assertUnauthorized();
        $this->getJson('/api/v1/invoices', $this->auth('ksef_wrong'))->assertUnauthorized();
        $this->getJson('/api/v1/invoices', $this->auth())->assertOk();

        $this->assertStringNotContainsString($this->token, (string) json_encode(ApiToken::query()->first()?->toArray()));
        $this->assertSame(ApiToken::hash($this->token), ApiToken::query()->firstOrFail()->token_hash);
        $this->assertNotNull(ApiToken::query()->firstOrFail()->last_used_at);
    }

    public function test_invoices_are_listed_filtered_and_shown_in_detail(): void
    {
        $this->getJson('/api/v1/invoices?filter=unpaid', $this->auth())->assertOk()
            ->assertJsonPath('data.0.number', 'FV/001')->assertJsonPath('data.0.gross', '123.00')->assertJsonPath('data.0.outstanding', '123.00')->assertJsonPath('data.0.buyer.name', 'Acme')->assertJsonPath('total', 1);
        $this->getJson('/api/v1/invoices?filter=paid', $this->auth())->assertJsonPath('total', 0);
        $this->getJson('/api/v1/invoices?filter=bogus', $this->auth())->assertUnprocessable();

        $id = Invoice::query()->firstOrFail()->id;
        $this->getJson("/api/v1/invoices/{$id}", $this->auth())->assertOk()->assertJsonPath('data.lines.0.name', 'Usługa')->assertJsonPath('data.ksef_number', 'K-1');
        $pdf = $this->get("/api/v1/invoices/{$id}/pdf", $this->auth());
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());
    }

    public function test_contractors_products_and_purchases_are_listed(): void
    {
        $this->getJson('/api/v1/contractors', $this->auth())->assertOk()->assertJsonPath('data.0.nip', '7762811692');
        $this->getJson('/api/v1/products', $this->auth())->assertOk()->assertJsonPath('data.0.net_price', '180.00');
        $this->company->receivedInvoices()->create(['ksef_number' => 'X-1', 'xml' => '<x/>', 'number' => 'ZAK/1', 'type' => 'VAT', 'issue_date' => '2026-11-20', 'seller_name' => 'Dostawca', 'currency' => 'PLN', 'gross' => '10.00', 'received_at' => now()]);
        $this->getJson('/api/v1/purchases', $this->auth())->assertOk()->assertJsonPath('data.0.seller.name', 'Dostawca');
    }

    public function test_a_token_sees_only_its_own_company_even_with_other_companies_and_users_around(): void
    {
        $other = Company::create(['name' => 'Other', 'nip' => '7762811692', 'environment' => 'test', 'auth_method' => 'manual']);
        $other->contractors()->create(['name' => 'Secret', 'nip' => '5260250995', 'country' => 'PL', 'address_line1' => 'y']);
        $theirs = $other->invoices()->create(['contractor_id' => $other->contractors()->firstOrFail()->id, 'numbering_series_id' => $other->numberingSeries()->create(['name' => 'S', 'format' => 'X{N}', 'reset' => 'never'])->id, 'issue_date' => '2026-12-01']);
        $theirs->forceFill(['number' => 'X1', 'status' => 'accepted', 'gross_total' => '5.00'])->save();
        $this->actingAs(User::factory()->create());   // a signed-in browser session must not change what the API sees

        $this->getJson('/api/v1/contractors', $this->auth())->assertJsonMissing(['name' => 'Secret']);
        $this->getJson("/api/v1/invoices/{$theirs->id}", $this->auth())->assertNotFound();

        $otherToken = ApiToken::issue($other, 'Other')['plain'];
        $this->getJson('/api/v1/contractors', $this->auth($otherToken))->assertJsonPath('data.0.name', 'Secret');
    }

    public function test_the_api_is_read_only_and_a_revoked_token_stops_working(): void
    {
        $this->postJson('/api/v1/invoices', [], $this->auth())->assertForbidden();
        $this->deleteJson('/api/v1/contractors', [], $this->auth())->assertStatus(405);

        ApiToken::query()->delete();
        $this->getJson('/api/v1/invoices', $this->auth())->assertUnauthorized();
    }

    public function test_an_owner_makes_and_revokes_tokens_and_sees_the_plain_one_once(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post('/integrations/tokens', ['name' => 'Księgowość'])->assertRedirect()->assertSessionHas('new_token');
        $plain = (string) session('new_token');
        $this->assertStringStartsWith('ksef_', $plain);
        $this->getJson('/api/v1/invoices', $this->auth($plain))->assertOk();

        $this->get('/integrations')->assertOk();
        $token = ApiToken::query()->where('name', 'Księgowość')->firstOrFail();
        $this->delete("/integrations/tokens/{$token->id}");
        $this->getJson('/api/v1/invoices', $this->auth($plain))->assertUnauthorized();
    }

    public function test_an_accountant_cannot_open_integrations(): void
    {
        $accountant = User::factory()->create();
        $accountant->role = 'accountant';
        $accountant->save();
        $this->actingAs($accountant);

        $this->get('/integrations')->assertForbidden();
        $this->post('/integrations/tokens', ['name' => 'x'])->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function draft(array $extra = []): array
    {
        return ['buyer' => ['name' => 'Nowy Klient', 'nip' => '5260250995', 'address_line1' => 'ul. Prosta 1, Warszawa'], 'lines' => [['name' => 'Usługa', 'quantity' => '2', 'unit_net_price' => '50.00', 'vat_rate' => '23']], ...$extra];
    }

    public function test_a_write_token_creates_a_draft_with_the_company_defaults_and_never_issues_it(): void
    {
        $this->company->forceFill(['default_payment_days' => 14, 'default_bank_account' => '61109010140000071219812874'])->save();
        $write = ApiToken::issue($this->company, 'Shop', true)['plain'];

        $response = $this->postJson('/api/v1/invoices', $this->draft(['issue_date' => '2026-12-01']), $this->auth($write))->assertCreated();

        $response->assertJsonPath('data.status', 'draft')->assertJsonPath('data.due_date', '2026-12-15')->assertJsonPath('data.buyer.name', 'Nowy Klient')->assertJsonPath('data.lines.0.name', 'Usługa');
        $invoice = Invoice::query()->findOrFail($response->json('data.id'));
        $this->assertTrue($invoice->isDraft());
        $this->assertNull($invoice->number, 'A draft has no number until a person issues it.');
        $this->assertSame('61109010140000071219812874', $invoice->bank_account);
    }

    public function test_a_buyer_known_by_nip_is_reused_and_a_bad_draft_is_refused(): void
    {
        $write = ApiToken::issue($this->company, 'Shop', true)['plain'];
        $before = $this->company->contractors()->count();

        $this->postJson('/api/v1/invoices', $this->draft(['buyer' => ['name' => 'Acme again', 'nip' => '7762811692', 'address_line1' => 'x']]), $this->auth($write))->assertCreated()->assertJsonPath('data.buyer.name', 'Acme');
        $this->assertSame($before, $this->company->contractors()->count());

        $this->postJson('/api/v1/invoices', ['lines' => []], $this->auth($write))->assertUnprocessable()->assertJsonValidationErrors(['lines', 'contractor_id']);
        $this->postJson('/api/v1/invoices', $this->draft(['lines' => [['name' => 'x', 'quantity' => '1', 'unit_net_price' => '1', 'vat_rate' => '99']]]), $this->auth($write))->assertUnprocessable()->assertJsonValidationErrors('lines.0.vat_rate');
    }

    public function test_a_draft_cannot_be_made_for_another_companys_contractor(): void
    {
        $other = Company::create(['name' => 'Other', 'nip' => '7762811692', 'environment' => 'test', 'auth_method' => 'manual']);
        $foreign = $other->contractors()->create(['name' => 'Secret', 'country' => 'PL', 'address_line1' => 'y']);
        $write = ApiToken::issue($this->company, 'Shop', true)['plain'];

        $this->postJson('/api/v1/invoices', $this->draft(['buyer' => null, 'contractor_id' => $foreign->id]), $this->auth($write))->assertUnprocessable()->assertJsonValidationErrors('contractor_id');
    }

    public function test_the_owner_chooses_whether_a_token_may_create_drafts(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post('/integrations/tokens', ['name' => 'Sklep', 'can_write' => true]);
        $this->post('/integrations/tokens', ['name' => 'Raporty']);

        $this->assertTrue(ApiToken::query()->where('name', 'Sklep')->firstOrFail()->can_write);
        $this->assertFalse(ApiToken::query()->where('name', 'Raporty')->firstOrFail()->can_write);
    }
}
