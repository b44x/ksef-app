<?php

namespace App\Providers;

use App\Audit\AuditObserver;
use App\Ksef\KsefGateway;
use App\Ksef\SdkKsefGateway;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\Payment;
use App\Models\ReceivedInvoice;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Support\ServiceProvider;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The HTTP client the KSeF SDK uses (any PSR-18 client works; tests replace it). Timeouts are set here and
        // TLS verification stays on.
        $this->app->singleton(ClientInterface::class, fn () => new Client([
            'timeout' => 30,
            'connect_timeout' => 10,
            'http_errors' => false,
        ]));
        $this->app->singleton(HttpFactory::class);
        $this->app->bind(RequestFactoryInterface::class, HttpFactory::class);
        $this->app->bind(StreamFactoryInterface::class, HttpFactory::class);

        $this->app->bind(KsefGateway::class, SdkKsefGateway::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The audit log hears about the things that matter to the books.
        $audit = new AuditObserver;
        Invoice::updated(fn (Invoice $i) => $audit->updatedInvoice($i));
        Invoice::deleted(fn (Invoice $i) => $audit->deletedInvoice($i));
        Payment::created(fn (Payment $p) => $audit->createdPayment($p));
        Payment::deleted(fn (Payment $p) => $audit->deletedPayment($p));
        InvoiceEmail::created(fn (InvoiceEmail $e) => $audit->createdEmail($e));
        ReceivedInvoice::created(fn (ReceivedInvoice $r) => $audit->createdPurchase($r));
    }
}
