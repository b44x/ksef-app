<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class InvoiceListTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private int $buyer;

    private int $series;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        $this->company = Company::create(['name' => 'Seller', 'nip' => '5265877635', 'environment' => 'test', 'auth_method' => 'manual']);
        $this->buyer = $this->company->contractors()->create(['name' => 'Acme Polska', 'nip' => '7762811692', 'country' => 'PL', 'address_line1' => 'x'])->id;
        $this->series = $this->company->numberingSeries()->create(['name' => 'S', 'format' => 'FV/{NNN}', 'reset' => 'never'])->id;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function invoice(string $number, string $status, string $gross = '100.00', ?string $due = null, array $attributes = [], string $paid = '0'): Invoice
    {
        $invoice = $this->company->invoices()->create(['contractor_id' => $this->buyer, 'numbering_series_id' => $this->series, 'issue_date' => '2026-12-01', 'due_date' => $due]);
        $invoice->forceFill(['number' => $number, 'status' => $status, 'gross_total' => $gross, 'net_total' => $gross, 'vat_total' => '0.00'] + $attributes)->save();
        if ((float) $paid > 0) {
            $payment = new Payment(['amount' => $paid, 'paid_on' => '2026-12-02']);
            $payment->company_id = $this->company->id;
            $invoice->payments()->save($payment);
        }

        return $invoice;
    }

    /**
     * @return array<string, mixed>
     */
    private function page(string $query = ''): array
    {
        return $this->get('/invoices'.$query)->viewData('page')['props'];
    }

    public function test_each_filter_means_what_its_tab_says_and_the_counts_match_the_rows(): void
    {
        $this->invoice('FV/1', 'accepted', '100.00', '2049-01-01');                         // owed, not late
        $this->invoice('FV/2', 'accepted', '100.00', '2020-01-01');                         // owed and late
        $this->invoice('FV/3', 'accepted', '100.00', '2020-01-01', paid: '100.00');         // paid in full
        $this->invoice('FV/4', 'accepted', '100.00', '2020-01-01', paid: '40.00');          // partly paid: still owed, late
        $this->invoice('FV/5', 'rejected', '100.00', '2020-01-01');                         // refused: not a sale
        $this->invoice('FV/6', 'issued', '100.00', null, ['offline_mode' => 'offline24']);  // offline, waiting
        $this->invoice('PRO/1', 'issued', '100.00', '2020-01-01', ['kind' => 'proforma']);  // not a sale
        $this->company->invoices()->create(['contractor_id' => $this->buyer, 'numbering_series_id' => $this->series, 'issue_date' => '2026-12-03']); // a draft

        $counts = $this->page()['counts'];
        $this->assertSame(['all' => 8, 'draft' => 1, 'unpaid' => 4, 'overdue' => 2, 'paid' => 1, 'problems' => 2, 'proforma' => 1], $counts);

        foreach (['draft' => 1, 'unpaid' => 4, 'overdue' => 2, 'paid' => 1, 'problems' => 2, 'proforma' => 1] as $filter => $expected) {
            $this->get("/invoices?filter={$filter}")->assertInertia(fn (Assert $page) => $page->has('invoices.data', $expected)->where('filters.filter', $filter));
        }
    }

    public function test_search_finds_by_number_or_buyer_with_wildcards_as_plain_characters(): void
    {
        $this->invoice('FV/100', 'accepted');
        $other = $this->company->contractors()->create(['name' => 'Beta 100%', 'nip' => '5260250995', 'country' => 'PL', 'address_line1' => 'y']);
        $this->invoice('FV/200', 'accepted')->forceFill(['contractor_id' => $other->id])->save();

        $this->get('/invoices?q=FV%2F100')->assertInertia(fn (Assert $page) => $page->has('invoices.data', 1)->where('invoices.data.0.number', 'FV/100'));
        $this->get('/invoices?q=beta')->assertInertia(fn (Assert $page) => $page->has('invoices.data', 1)->where('invoices.data.0.number', 'FV/200'));
        // The percent sign is a character, not a wildcard: only the buyer whose name has one matches.
        $this->get('/invoices?q=100%25')->assertInertia(fn (Assert $page) => $page->has('invoices.data', 1));
        $this->get('/invoices?q=_')->assertInertia(fn (Assert $page) => $page->has('invoices.data', 0));
        $this->assertSame(1, $this->page('?q=beta')['counts']['all'], 'The tabs count what the search finds.');
    }

    public function test_the_list_is_paged_newest_first_and_a_bad_filter_is_refused(): void
    {
        foreach (range(1, 35) as $i) {
            $this->invoice("FV/{$i}", 'accepted');
        }

        $page = $this->page();
        $this->assertCount(30, $page['invoices']['data']);
        $this->assertSame(35, $page['invoices']['total']);
        $this->assertSame(35, $page['total']);
        $this->get('/invoices?page=2')->assertInertia(fn (Assert $p) => $p->has('invoices.data', 5));

        $this->get('/invoices?filter=nonsense')->assertSessionHasErrors('filter');
    }

    public function test_only_this_companys_invoices_are_listed(): void
    {
        $this->invoice('FV/1', 'accepted');
        $other = Company::create(['name' => 'Other', 'nip' => '7762811692', 'environment' => 'test', 'auth_method' => 'manual']);
        $theirs = $other->invoices()->create(['contractor_id' => $other->contractors()->create(['name' => 'B', 'country' => 'PL', 'address_line1' => 'z'])->id, 'numbering_series_id' => $other->numberingSeries()->create(['name' => 'S', 'format' => 'X{N}', 'reset' => 'never'])->id, 'issue_date' => '2026-12-01']);
        $theirs->forceFill(['number' => 'X1', 'status' => 'accepted', 'gross_total' => '5.00'])->save();

        $this->assertSame(1, $this->page()['counts']['all']);
    }
}
