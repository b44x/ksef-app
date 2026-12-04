<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\ReceivedInvoice;
use App\Models\User;
use App\Receiving\ReadInvoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PurchaseXml;
use Tests\TestCase;

class PayablesTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        $this->company = Company::create(['name' => 'Seller sp. z o.o.', 'nip' => '5265877635', 'environment' => 'test', 'auth_method' => 'token', 'credentials' => ['token' => 't']]);
    }

    private function purchase(int $seed, ?string $due, string $gross = '349.95'): ReceivedInvoice
    {
        $xml = PurchaseXml::make("FV/{$seed}/2026", due: $due);

        return $this->company->receivedInvoices()->create([
            'ksef_number' => PurchaseXml::ksefNumber($seed), 'xml' => $xml, 'number' => "FV/{$seed}/2026", 'type' => 'VAT', 'issue_date' => '2026-11-20',
            'seller_name' => 'Dostawca', 'seller_nip' => '7762811692', 'currency' => 'PLN', 'gross' => $gross, 'received_at' => now(), 'due_date' => $due,
        ]);
    }

    private function paidOn(ReceivedInvoice $invoice): ?string
    {
        return ReceivedInvoice::query()->findOrFail($invoice->id)->paid_on?->toDateString();
    }

    public function test_the_due_date_is_read_from_the_invoice(): void
    {
        $this->assertSame('2026-12-15', app(ReadInvoice::class)->summary(PurchaseXml::make(due: '2026-12-15'))['due_date']);
        $this->assertNull(app(ReadInvoice::class)->summary(PurchaseXml::make())['due_date']);
    }

    public function test_an_invoice_can_be_marked_as_paid_and_back_and_only_by_its_company(): void
    {
        $invoice = $this->purchase(1, '2020-01-01');
        $this->assertTrue($invoice->isOverdue());

        $this->post("/purchases/{$invoice->id}/paid", ['paid_on' => '2026-12-02'])->assertSessionHasNoErrors();
        $this->assertSame('2026-12-02', $this->paidOn($invoice));
        $this->assertFalse(ReceivedInvoice::query()->findOrFail($invoice->id)->isOverdue(), 'A paid invoice is not late.');

        $this->delete("/purchases/{$invoice->id}/paid");
        $this->assertNull($this->paidOn($invoice));

        $this->post("/purchases/{$invoice->id}/paid");
        $this->assertSame(now()->toDateString(), $this->paidOn($invoice), 'Today by default.');

        $other = Company::create(['name' => 'Other', 'nip' => '7762811692', 'environment' => 'test', 'auth_method' => 'token', 'credentials' => ['token' => 't']]);
        $foreign = $other->receivedInvoices()->create(['ksef_number' => PurchaseXml::ksefNumber(9), 'xml' => '<x/>', 'number' => 'X', 'type' => 'VAT', 'issue_date' => '2026-11-20', 'seller_name' => 'S', 'currency' => 'PLN', 'gross' => '1.00', 'received_at' => now()]);
        $this->post("/purchases/{$foreign->id}/paid")->assertNotFound();
        $this->post("/purchases/{$invoice->id}/paid", ['paid_on' => 'soon'])->assertSessionHasErrors('paid_on');
    }

    public function test_the_list_shows_due_dates_and_can_hide_what_is_paid(): void
    {
        $paid = $this->purchase(1, '2026-12-10');
        $this->purchase(2, '2020-01-01');
        $paid->forceFill(['paid_on' => '2026-12-02'])->save();

        $all = $this->get('/purchases')->viewData('page')['props']['invoices']['data'];
        $this->assertCount(2, $all);
        $this->get('/purchases?unpaid=1')->assertInertia(fn (Assert $page) => $page->has('invoices.data', 1)->where('invoices.data.0.overdue', true)->where('filters.unpaid', true));
    }

    public function test_the_dashboard_adds_up_what_is_owed_to_suppliers_and_how_much_is_late(): void
    {
        $this->purchase(1, '2020-01-01', '100.00');
        $this->purchase(2, '2049-01-01', '50.00');
        $this->purchase(3, null, '25.00');
        $this->purchase(4, '2020-01-01', '999.00')->forceFill(['paid_on' => '2026-12-01'])->save();

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('kpi.payables.count', 3)
            ->where('kpi.payables.amount', '175.00')
            ->where('kpi.payables.overdue', '100.00')
            ->where('kpi.payables.overdue_count', 1));
    }

    public function test_a_purchase_gets_a_category_that_filters_the_list_and_adds_up_in_the_costs_report(): void
    {
        $fuel = $this->purchase(1, null, '100.00');
        $this->purchase(2, null, '50.00')->forceFill(['category' => 'Paliwo'])->save();
        $this->purchase(3, null, '25.00');

        $this->post("/purchases/{$fuel->id}/category", ['category' => '  Paliwo '])->assertSessionHasNoErrors();
        $this->assertSame('Paliwo', ReceivedInvoice::query()->findOrFail($fuel->id)->category);

        $this->get('/purchases?category=Paliwo')->assertInertia(fn (Assert $page) => $page->has('invoices.data', 2)->where('categories', ['Paliwo']));
        $this->get('/purchases?category=-')->assertInertia(fn (Assert $page) => $page->has('invoices.data', 1));

        $this->get('/reports?period=custom&from=2026-11-01&to=2026-11-30')->assertInertia(fn (Assert $page) => $page
            ->where('costs.0.category', 'Paliwo')->where('costs.0.gross', '150.00')->where('costs.0.count', 2)
            ->where('costs.1.category', null)->where('costs.1.gross', '25.00'));

        $this->post("/purchases/{$fuel->id}/category", ['category' => ''])->assertSessionHasNoErrors();
        $this->assertNull(ReceivedInvoice::query()->findOrFail($fuel->id)->category);
        $this->post("/purchases/{$fuel->id}/category", ['category' => str_repeat('x', 61)])->assertSessionHasErrors('category');
    }

    public function test_a_category_cannot_be_set_on_another_companys_purchase_or_by_an_accountant(): void
    {
        $other = Company::create(['name' => 'Other', 'nip' => '7762811692', 'environment' => 'test', 'auth_method' => 'token', 'credentials' => ['token' => 't']]);
        $foreign = $other->receivedInvoices()->create(['ksef_number' => PurchaseXml::ksefNumber(9), 'xml' => '<x/>', 'number' => 'X', 'type' => 'VAT', 'issue_date' => '2026-11-20', 'seller_name' => 'S', 'currency' => 'PLN', 'gross' => '1.00', 'received_at' => now()]);
        $this->post("/purchases/{$foreign->id}/category", ['category' => 'x'])->assertNotFound();

        $own = $this->purchase(1, null);
        $accountant = User::factory()->create();
        $accountant->role = 'accountant';
        $accountant->save();
        $this->actingAs($accountant)->post("/purchases/{$own->id}/category", ['category' => 'x'])->assertForbidden();
    }
}
