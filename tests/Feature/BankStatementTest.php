<?php

namespace Tests\Feature;

use App\Banking\StatementReader;
use App\Invoicing\IssueInvoice;
use App\Ksef\KsefGateway;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Support\FakeGateway;
use Tests\TestCase;

class BankStatementTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        $this->app->instance(KsefGateway::class, new FakeGateway);
        $this->company = Company::create(['name' => 'Seller', 'nip' => '5265877635', 'address_line1' => 'x', 'environment' => 'test', 'auth_method' => 'token', 'credentials' => ['token' => 't']]);
    }

    private function invoice(string $buyer, string $nip, string $price, string $date = '2026-12-01'): Invoice
    {
        $contractor = $this->company->contractors()->firstOrCreate(['name' => $buyer], ['nip' => $nip, 'country' => 'PL', 'address_line1' => 'y']);
        $series = $this->company->numberingSeries()->firstOrCreate(['name' => 'S'], ['format' => 'FV/{NNN}/{YYYY}', 'reset' => 'yearly', 'is_default' => true]);
        $invoice = $this->company->invoices()->create(['contractor_id' => $contractor->id, 'numbering_series_id' => $series->id, 'issue_date' => $date]);
        $invoice->lines()->create(['position' => 1, 'name' => 'Usługa', 'unit' => 'szt.', 'quantity' => '1', 'unit_net_price' => $price, 'vat_rate' => '23']);

        return app(IssueInvoice::class)($invoice);
    }

    private function csv(string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('wyciag.csv', $content);
    }

    public function test_amounts_and_dates_are_read_the_way_polish_banks_write_them(): void
    {
        $this->assertSame('1234.56', StatementReader::amount('1 234,56')?->toString(2));
        $this->assertSame('1234.56', StatementReader::amount('+1.234,56 PLN')?->toString(2));
        $this->assertSame('1234.56', StatementReader::amount('1,234.56')?->toString(2));
        $this->assertSame('-50.00', StatementReader::amount('-50,00')?->toString(2));
        $this->assertNull(StatementReader::amount('abc'));
        $this->assertNull(StatementReader::amount('1,2,3,4x'));

        $this->assertSame('2026-12-01', StatementReader::date('01.12.2026'));
        $this->assertSame('2026-12-01', StatementReader::date('2026-12-01'));
        $this->assertSame('2026-12-01', StatementReader::date('01/12/2026'));
        $this->assertNull(StatementReader::date('30.02.2026'));
        $this->assertNull(StatementReader::date('yesterday'));
    }

    public function test_only_incoming_payments_are_read_and_a_file_without_them_is_refused(): void
    {
        $file = $this->csv("Data księgowania;Kwota;Tytuł operacji;Nadawca\n01.12.2026;1 230,00;Zapłata FV/001/2026;Acme\n02.12.2026;-99,00;Opłata;Bank\n03.12.2026;;Brak;\n");
        $rows = StatementReader::read((string) $file->getRealPath());

        $this->assertCount(1, $rows);
        $this->assertSame(['line' => 2, 'date' => '2026-12-01', 'amount' => '1230.00', 'title' => 'Zapłata FV/001/2026', 'counterparty' => 'Acme'], $rows[0]);

        $this->postJson('/payments/import/preview', ['file' => $this->csv("Data;Kwota\n01.12.2026;-5,00\n")])->assertUnprocessable();
        $this->postJson('/payments/import/preview', ['file' => $this->csv("foo;bar\n1;2\n")])->assertUnprocessable();
    }

    public function test_a_payment_is_matched_by_the_invoice_number_in_the_title_even_when_the_amount_differs(): void
    {
        $this->invoice('Acme', '7762811692', '1000.00');   // FV/001/2026, 1230.00

        $csv = "Data;Kwota;Tytuł;Nadawca\n01.12.2026;500,00;zapłata za fv 001-2026 część;Jan Kowalski\n";
        $match = $this->postJson('/payments/import/preview', ['file' => $this->csv($csv)])->assertOk()->json('payments.0.match');

        $this->assertSame('FV/001/2026', $match['number']);
        $this->assertSame('high', $match['confidence']);
        $this->assertSame('1230.00', $match['outstanding']);
    }

    public function test_an_exact_amount_with_the_payers_name_is_sure_and_an_exact_amount_alone_is_to_check(): void
    {
        $this->invoice('Acme Polska sp. z o.o.', '7762811692', '1000.00');
        $this->invoice('Beta', '5260250995', '2000.00');   // 2460.00

        $csv = "Data;Kwota;Tytuł;Nadawca\n01.12.2026;1230,00;przelew;ACME POLSKA SP. Z O.O.\n02.12.2026;2460,00;przelew;ktoś inny\n03.12.2026;9,99;nic;nikt\n";
        $rows = $this->postJson('/payments/import/preview', ['file' => $this->csv($csv)])->assertOk()->json('payments');

        $this->assertSame(['FV/001/2026', 'high'], [$rows[0]['match']['number'], $rows[0]['match']['confidence']]);
        $this->assertSame(['FV/002/2026', 'medium'], [$rows[1]['match']['number'], $rows[1]['match']['confidence']]);
        $this->assertNull($rows[2]['match']);
    }

    public function test_equally_good_candidates_are_left_to_a_person_and_an_invoice_is_matched_once(): void
    {
        $this->invoice('Acme', '7762811692', '1000.00');
        $this->invoice('Beta', '5260250995', '1000.00');   // both 1230.00

        $rows = $this->postJson('/payments/import/preview', ['file' => $this->csv("Data;Kwota;Tytuł;Nadawca\n01.12.2026;1230,00;przelew;ktoś\n")])->json('payments');
        $this->assertNull($rows[0]['match'], 'Two invoices fit the amount: no guess.');

        $this->invoice('Gamma', '2472557490', '3000.00');   // 3690.00
        $twice = "Data;Kwota;Tytuł;Nadawca\n01.12.2026;3690,00;FV/003/2026;Gamma\n02.12.2026;3690,00;FV/003/2026;Gamma\n";
        $rows = $this->postJson('/payments/import/preview', ['file' => $this->csv($twice)])->json('payments');
        $this->assertNotNull($rows[0]['match']);
        $this->assertNull($rows[1]['match'], 'The same invoice is not matched by two lines.');
    }

    public function test_confirming_records_the_payments_and_never_pays_more_than_is_left(): void
    {
        $invoice = $this->invoice('Acme', '7762811692', '1000.00');

        $this->post('/payments/import/confirm', ['payments' => [
            ['invoice_id' => $invoice->id, 'amount' => '1230.00', 'paid_on' => '2026-12-02', 'note' => 'Zapłata FV/001/2026'],
            ['invoice_id' => $invoice->id, 'amount' => '5.00', 'paid_on' => '2026-12-03'],
            ['invoice_id' => 9999, 'amount' => '1.00', 'paid_on' => '2026-12-03'],
        ]])->assertRedirect('/invoices')->assertSessionHas('status');

        $this->assertSame(1, Payment::query()->count());
        $this->assertSame('paid', $invoice->fresh()->paymentStatus()->value);
        $this->assertSame('Zapłata FV/001/2026', Payment::query()->firstOrFail()->note);
    }

    public function test_another_companys_invoice_cannot_be_paid_and_the_input_is_validated(): void
    {
        $other = Company::create(['name' => 'Other', 'nip' => '7762811692', 'environment' => 'test', 'auth_method' => 'token', 'credentials' => ['token' => 't']]);
        $foreign = $other->invoices()->create(['contractor_id' => $other->contractors()->create(['name' => 'B', 'country' => 'PL', 'address_line1' => 'z'])->id, 'numbering_series_id' => $other->numberingSeries()->create(['name' => 'S', 'format' => 'X{N}', 'reset' => 'never'])->id, 'issue_date' => '2026-12-01']);
        $foreign->forceFill(['status' => 'issued', 'gross_total' => '10.00'])->save();

        $this->post('/payments/import/confirm', ['payments' => [['invoice_id' => $foreign->id, 'amount' => '10.00', 'paid_on' => '2026-12-02']]]);
        $this->assertSame(0, Payment::query()->count());

        $this->post('/payments/import/confirm', ['payments' => []])->assertSessionHasErrors('payments');
        $this->post('/payments/import/confirm', ['payments' => [['invoice_id' => 1, 'amount' => '-5', 'paid_on' => '2026-12-02']]])->assertSessionHasErrors('payments.0.amount');
    }
}
