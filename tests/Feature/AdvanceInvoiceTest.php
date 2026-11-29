<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Invoicing\InvoiceNotReady;
use App\Invoicing\IssueInvoice;
use App\Ksef\KsefGateway;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use App\Pdf\InvoicePdf;
use App\Pdf\InvoiceView;
use B4x\Ksef\Support\KsefNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeGateway;
use Tests\TestCase;

class AdvanceInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private int $buyerId;

    private int $seriesId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        $this->app->instance(KsefGateway::class, new FakeGateway);
        $this->company = Company::create(['name' => 'Seller', 'nip' => '5265877635', 'address_line1' => 'x', 'environment' => 'test', 'auth_method' => 'token', 'credentials' => ['token' => 't']]);
        $this->buyerId = $this->company->contractors()->create(['nip' => '7762811692', 'name' => 'Buyer', 'country' => 'PL', 'address_line1' => 'y'])->id;
        $this->seriesId = $this->company->numberingSeries()->create(['name' => 'S', 'format' => 'FV/{NNN}/{YYYY}', 'reset' => 'yearly', 'is_default' => true])->id;
    }

    private function advance(string $amount = '1230.00'): Invoice
    {
        $draft = $this->company->invoices()->create(['kind' => 'advance', 'contractor_id' => $this->buyerId, 'numbering_series_id' => $this->seriesId, 'issue_date' => '2026-12-01', 'advance_amount' => $amount, 'advance_rate' => '23', 'advance_paid_on' => '2026-12-01']);
        $draft->lines()->create(['position' => 1, 'name' => 'Oprogramowanie na zamówienie', 'unit' => 'szt.', 'quantity' => '1', 'unit_net_price' => '5000.00', 'vat_rate' => '23']);

        return app(IssueInvoice::class)($draft);
    }

    private function accepted(Invoice $invoice, int $seed = 1): Invoice
    {
        $base = '5265877635-20261201-4F2A91C07B'.str_pad((string) $seed, 2, '0', STR_PAD_LEFT);
        $invoice->forceFill(['status' => InvoiceStatus::Accepted, 'ksef_number' => $base.'-'.KsefNumber::crc8($base)])->save();

        return $invoice->fresh();
    }

    public function test_an_advance_invoice_takes_the_tax_out_of_the_payment_and_is_already_paid(): void
    {
        $advance = $this->advance();

        $this->assertStringContainsString('<RodzajFaktury>ZAL</RodzajFaktury>', (string) $advance->xml);
        $this->assertSame('1000.00', $advance->net_total, '1230.00 gross at 23% is 1000.00 net.');
        $this->assertSame('230.00', $advance->vat_total);
        $this->assertSame('1230.00', $advance->gross_total);
        $this->assertSame('paid', $advance->fresh()->paymentStatus()->value, 'The money has been received.');
        $this->assertSame('2026-12-01', $advance->payments()->first()->paid_on->toDateString());
    }

    public function test_an_advance_invoice_needs_its_amount_rate_and_day(): void
    {
        $draft = $this->company->invoices()->create(['kind' => 'advance', 'contractor_id' => $this->buyerId, 'numbering_series_id' => $this->seriesId, 'issue_date' => '2026-12-01']);
        $draft->lines()->create(['position' => 1, 'name' => 'x', 'unit' => 'szt.', 'quantity' => '1', 'unit_net_price' => '10', 'vat_rate' => '23']);

        try {
            app(IssueInvoice::class)($draft);
            $this->fail('An advance without an amount must be refused.');
        } catch (InvoiceNotReady $e) {
            $this->assertContains('Enter the advance amount received.', $e->problems);
        }
    }

    public function test_the_final_invoice_shows_only_what_remains_to_pay(): void
    {
        $advance = $this->accepted($this->advance());

        $this->post("/invoices/{$advance->id}/settle")->assertRedirect();
        $draft = Invoice::query()->where('kind', 'settlement')->firstOrFail();
        $this->assertSame([$advance->id], $draft->advances->pluck('id')->all());
        $this->assertSame(['Oprogramowanie na zamówienie'], $draft->lines->pluck('name')->all());

        $final = app(IssueInvoice::class)($draft);

        $this->assertStringContainsString('<RodzajFaktury>ROZ</RodzajFaktury>', (string) $final->xml);
        $this->assertSame('4000.00', $final->net_total, '5000.00 sold less the 1000.00 net already invoiced.');
        $this->assertSame('920.00', $final->vat_total);
        $this->assertSame('4920.00', $final->gross_total, '6150.00 sale less the 1230.00 advance.');
        $this->assertSame('unpaid', $final->fresh()->paymentStatus()->value);
    }

    public function test_only_an_accepted_advance_for_the_same_buyer_and_currency_can_be_settled(): void
    {
        $advance = $this->advance();   // issued, not accepted
        $this->post("/invoices/{$advance->id}/settle")->assertForbidden();

        $other = $this->company->contractors()->create(['nip' => '5260250995', 'name' => 'Other', 'country' => 'PL', 'address_line1' => 'z']);
        $accepted = $this->accepted($advance);
        $draft = $this->company->invoices()->create(['kind' => 'settlement', 'contractor_id' => $other->id, 'numbering_series_id' => $this->seriesId, 'issue_date' => '2026-12-05']);
        $draft->lines()->create(['position' => 1, 'name' => 'x', 'unit' => 'szt.', 'quantity' => '1', 'unit_net_price' => '5000', 'vat_rate' => '23']);
        $draft->advances()->attach($accepted->id);

        $this->expectException(InvoiceNotReady::class);
        app(IssueInvoice::class)($draft);
    }

    public function test_the_live_totals_of_an_advance_and_of_a_final_invoice(): void
    {
        $this->postJson('/invoices/preview', ['kind' => 'advance', 'advance_amount' => '1230.00', 'advance_rate' => '23', 'lines' => []])
            ->assertOk()->assertJsonPath('net', '1000.00')->assertJsonPath('vat', '230.00');

        $advance = $this->accepted($this->advance());
        $this->postJson('/invoices/preview', ['kind' => 'settlement', 'advance_ids' => [$advance->id], 'lines' => [['name' => 'x', 'quantity' => '1', 'unit_net_price' => '5000.00', 'vat_rate' => '23']]])
            ->assertOk()->assertJsonPath('gross', '6150.00')->assertJsonPath('advances_paid', '1230.00')->assertJsonPath('to_pay', '4920.00');
    }

    public function test_the_forms_save_the_advance_details_and_the_pdf_shows_them(): void
    {
        $this->post('/invoices', [
            'kind' => 'advance', 'contractor_id' => $this->buyerId, 'numbering_series_id' => $this->seriesId, 'issue_date' => '2026-12-01',
            'advance_amount' => '500.00', 'advance_rate' => '8', 'advance_paid_on' => '2026-11-30',
            'lines' => [['name' => 'Zamówienie', 'unit' => 'szt.', 'quantity' => '1', 'unit_net_price' => '1000', 'vat_rate' => '8']],
        ])->assertSessionHasNoErrors();
        $draft = $this->company->invoices()->latest('id')->firstOrFail();
        $this->assertSame('500.00', $draft->advance_amount);

        $issued = app(IssueInvoice::class)($draft);
        $html = app(InvoicePdf::class)->html(app(InvoiceView::class)->sales($issued), 'pl');
        $this->assertStringContainsString('Faktura zaliczkowa', $html);
        $this->assertStringContainsString('500.00', $html);

        $advance = $this->accepted($this->advance(), 2);
        $this->post('/invoices', [
            'kind' => 'settlement', 'contractor_id' => $this->buyerId, 'numbering_series_id' => $this->seriesId, 'issue_date' => '2026-12-05', 'advance_ids' => [$advance->id],
            'lines' => [['name' => 'Sprzedaż', 'unit' => 'szt.', 'quantity' => '1', 'unit_net_price' => '5000', 'vat_rate' => '23']],
        ])->assertSessionHasNoErrors();
        $final = app(IssueInvoice::class)($this->company->invoices()->latest('id')->firstOrFail());
        $finalHtml = app(InvoicePdf::class)->html(app(InvoiceView::class)->sales($final), 'pl');
        $this->assertStringContainsString('Rozliczone zaliczki', $finalHtml);
        $this->assertStringContainsString('4920.00', $finalHtml);
    }
}
