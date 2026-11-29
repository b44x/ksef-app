<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Invoicing\IssueInvoice;
use App\Ksef\KsefGateway;
use App\Models\Company;
use App\Models\User;
use App\Pdf\InvoicePdf;
use App\Pdf\UpoView;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Support\FakeGateway;
use Tests\TestCase;

class UpoPdfTest extends TestCase
{
    use RefreshDatabase;

    private function sample(): string
    {
        return (string) file_get_contents(__DIR__.'/../Support/upo-sample.xml');
    }

    public function test_a_real_upo_from_ksef_is_read(): void
    {
        $upo = UpoView::parse($this->sample());

        $this->assertSame('2732455675', $upo['context_nip']);
        $this->assertSame('FA (3)', $upo['form']);
        $this->assertStringContainsString('Ministerstwo Finansów', $upo['receiver']);
        $this->assertCount(1, $upo['documents']);
        $this->assertSame('2732455675-20261129-93373C400000-BA', $upo['documents'][0]['ksef_number']);
        $this->assertSame('FV/001/2026', $upo['documents'][0]['number']);
        $this->assertSame('2026-11-29 20:56:14', $upo['documents'][0]['sent_at']);
        $this->assertSame('Online', $upo['documents'][0]['mode']);
    }

    public function test_something_that_is_not_a_upo_is_refused(): void
    {
        foreach (['not xml', '<other/>', '<Potwierdzenie xmlns="http://upo.schematy.mf.gov.pl/KSeF/v4-3"/>'] as $xml) {
            try {
                UpoView::parse($xml);
                $this->fail('Should be refused: '.$xml);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_pdf_has_the_facts_in_the_chosen_language_and_is_a_pdf(): void
    {
        $html = app(InvoicePdf::class)->upoHtml($this->sample(), 'pl');

        $this->assertStringContainsString('Urzędowe poświadczenie odbioru (UPO)', $html);
        $this->assertStringContainsString('2732455675-20261129-93373C400000-BA', $html);
        $this->assertStringContainsString('nbLmnUhLyspB3Y9Vr56714IwXuJLgfZpwMCl+J6PFaU=', $html);
        $this->assertStringStartsWith('%PDF', app(InvoicePdf::class)->renderUpo($this->sample(), 'en'));
    }

    public function test_the_page_serves_the_stored_upo_as_pdf_only_for_an_accepted_invoice(): void
    {
        $this->actingAs(User::factory()->create());
        $this->app->instance(KsefGateway::class, new FakeGateway);
        $company = Company::create(['name' => 'Seller', 'nip' => '5265877635', 'address_line1' => 'x', 'environment' => 'test', 'auth_method' => 'token', 'credentials' => ['token' => 't']]);
        $buyer = $company->contractors()->create(['nip' => '7762811692', 'name' => 'B', 'country' => 'PL', 'address_line1' => 'y']);
        $series = $company->numberingSeries()->create(['name' => 'S', 'format' => 'FV/{NNN}', 'reset' => 'never']);
        $invoice = $company->invoices()->create(['contractor_id' => $buyer->id, 'numbering_series_id' => $series->id, 'issue_date' => '2026-12-01']);
        $invoice->lines()->create(['position' => 1, 'name' => 'x', 'unit' => 'szt.', 'quantity' => '1', 'unit_net_price' => '10', 'vat_rate' => '23']);
        $invoice = app(IssueInvoice::class)($invoice);

        $this->get("/invoices/{$invoice->id}/upo.pdf")->assertNotFound();   // not accepted yet

        $invoice->forceFill(['status' => InvoiceStatus::Accepted, 'ksef_number' => 'x', 'ksef_session_reference' => 's', 'ksef_invoice_reference' => 'i', 'ksef_invoice_hash' => 'h', 'upo_xml' => $this->sample()])->save();
        $response = $this->get("/invoices/{$invoice->id}/upo.pdf?lang=pl");

        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', (string) $response->getContent());
    }
}
