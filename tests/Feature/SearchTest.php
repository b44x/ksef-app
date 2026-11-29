<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SearchTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        $this->company = Company::create(['name' => 'Seller', 'nip' => '5265877635', 'environment' => 'test', 'auth_method' => 'manual']);
        $buyer = $this->company->contractors()->create(['name' => 'Acme Polska', 'nip' => '7762811692', 'country' => 'PL', 'address_line1' => 'x']);
        $series = $this->company->numberingSeries()->create(['name' => 'S', 'format' => 'FV/{NNN}', 'reset' => 'never']);
        $issued = $this->company->invoices()->create(['contractor_id' => $buyer->id, 'numbering_series_id' => $series->id, 'issue_date' => '2026-12-01']);
        $issued->forceFill(['number' => 'FV/100/2026', 'status' => 'issued'])->save();
        $this->company->invoices()->create(['contractor_id' => $buyer->id, 'numbering_series_id' => $series->id, 'issue_date' => '2026-12-02']);
        $this->company->products()->create(['name' => 'Konsultacje IT', 'unit' => 'godz.', 'net_price' => '180.00', 'vat_rate' => '23']);
    }

    /**
     * @return list<array<string, string>>
     */
    private function search(string $q): array
    {
        return $this->getJson('/search?q='.urlencode($q))->assertOk()->json('results');
    }

    public function test_it_finds_invoices_by_number_or_buyer_and_sends_drafts_to_the_editor(): void
    {
        $byNumber = $this->search('FV/100');
        $this->assertSame('invoice', $byNumber[0]['type']);
        $this->assertStringStartsWith('/invoices/', $byNumber[0]['url']);
        $this->assertStringNotContainsString('/edit', $byNumber[0]['url']);

        $byBuyer = $this->search('acme');
        $this->assertCount(3, $byBuyer, 'Two invoices and the contractor.');
        $drafts = array_values(array_filter($byBuyer, fn (array $r): bool => $r['title'] === 'Draft'));
        $this->assertStringContainsString('/edit', $drafts[0]['url']);
    }

    public function test_it_finds_contractors_by_nip_and_products_by_name(): void
    {
        $this->assertSame('contractor', $this->search('7762811692')[0]['type']);
        $this->assertSame('product', $this->search('konsult')[0]['type']);
    }

    public function test_short_or_wildcard_queries_find_nothing_and_other_companies_are_invisible(): void
    {
        $this->assertSame([], $this->search('a'));
        $this->assertSame([], $this->search('%%'));
        $this->assertSame([], $this->search('_ _'));

        $other = Company::create(['name' => 'Other', 'nip' => '7762811692', 'environment' => 'test', 'auth_method' => 'manual']);
        $other->contractors()->create(['name' => 'Secret Buyer', 'nip' => '5260250995', 'country' => 'PL', 'address_line1' => 'z']);
        $this->assertSame([], $this->search('Secret'));
    }

    public function test_it_needs_a_login(): void
    {
        auth()->logout();
        $this->getJson('/search?q=acme')->assertUnauthorized();
    }
}
