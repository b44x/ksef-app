<?php

namespace Tests\Feature;

use App\Audit\Audit;
use App\Invoicing\IssueInvoice;
use App\Ksef\KsefGateway;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeGateway;
use Tests\TestCase;

class AuditTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['name' => 'Anna']));
        $this->app->instance(KsefGateway::class, new FakeGateway);
        $this->company = Company::create(['name' => 'Seller', 'nip' => '5265877635', 'address_line1' => 'x', 'environment' => 'test', 'auth_method' => 'token', 'credentials' => ['token' => 't']]);
    }

    private function issued(): Invoice
    {
        $buyer = $this->company->contractors()->create(['nip' => '7762811692', 'name' => 'Buyer', 'country' => 'PL', 'address_line1' => 'y']);
        $series = $this->company->numberingSeries()->create(['name' => 'S', 'format' => 'FV/{NNN}/{YYYY}', 'reset' => 'yearly', 'is_default' => true]);
        $invoice = $this->company->invoices()->create(['contractor_id' => $buyer->id, 'numbering_series_id' => $series->id, 'issue_date' => '2026-12-01']);
        $invoice->lines()->create(['position' => 1, 'name' => 'Usługa', 'unit' => 'szt.', 'quantity' => '1', 'unit_net_price' => '100', 'vat_rate' => '23']);

        return app(IssueInvoice::class)($invoice);
    }

    public function test_issuing_paying_and_deleting_are_recorded_with_who_did_them(): void
    {
        $invoice = $this->issued();
        $this->post("/invoices/{$invoice->id}/payments/settle");

        $events = AuditLog::query()->orderBy('id')->pluck('event')->all();
        $this->assertSame(['invoice.issued', 'payment.recorded'], $events);
        $issued = AuditLog::query()->where('event', 'invoice.issued')->firstOrFail();
        $this->assertSame('FV/001/2026', $issued->subject);
        $this->assertSame('Anna', $issued->user_name);
        $this->assertSame('123.00', $issued->context['gross']);

        $this->delete('/payments/'.$invoice->payments()->first()->id);
        $this->assertContains('payment.deleted', AuditLog::query()->pluck('event')->all());
    }

    public function test_status_changes_and_draft_deletion_are_recorded_and_other_edits_are_not(): void
    {
        $invoice = $this->issued();
        $invoice->forceFill(['notes' => 'changed'])->save();
        $invoice->forceFill(['status' => 'accepted', 'ksef_number' => 'x'])->save();

        $this->assertSame(['invoice.issued', 'invoice.accepted'], AuditLog::query()->orderBy('id')->pluck('event')->all());

        $draft = $this->company->invoices()->create(['contractor_id' => $invoice->contractor_id, 'numbering_series_id' => $invoice->numbering_series_id, 'issue_date' => '2026-12-02']);
        $this->delete("/invoices/{$draft->id}");
        $this->assertTrue(AuditLog::query()->where('event', 'invoice.deleted')->exists());
    }

    public function test_the_mail_server_password_never_reaches_the_log(): void
    {
        $this->put('/company/mail-server', ['host' => 'smtp.example.com', 'port' => '587', 'encryption' => 'tls', 'username' => 'u', 'password' => 'topsecret', 'from_address' => 'a@b.c']);

        $row = AuditLog::query()->where('event', 'mail_server.changed')->firstOrFail();
        $this->assertSame('smtp.example.com', $row->subject);
        $this->assertStringNotContainsString('topsecret', json_encode($row->toArray(), JSON_THROW_ON_ERROR));
    }

    public function test_the_page_lists_newest_first_filters_and_is_not_editable(): void
    {
        $this->issued();
        Audit::record('backup.downloaded', $this->company->id);

        $this->get('/audit')->assertInertia(fn (Assert $page) => $page->component('Audit')->where('logs.data.0.event', 'backup.downloaded')->has('logs.data', 2));
        $this->get('/audit?event=invoice')->assertInertia(fn (Assert $page) => $page->has('logs.data', 1)->where('logs.data.0.event', 'invoice.issued'));
        $this->get('/audit?q=FV%2F001')->assertInertia(fn (Assert $page) => $page->has('logs.data', 1));
        $this->get('/audit?q=%25')->assertInertia(fn (Assert $page) => $page->has('logs.data', 0));
        $this->delete('/audit')->assertStatus(405);
    }

    public function test_a_failing_log_never_breaks_the_action(): void
    {
        Schema::drop('audit_logs');

        $invoice = $this->issued();

        $this->assertNotNull($invoice->number);
    }
}
