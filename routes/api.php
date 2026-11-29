<?php

use App\Http\Controllers\Api\ApiController;
use Illuminate\Support\Facades\Route;

// The read-only API: /api/v1/... with "Authorization: Bearer <token>" (tokens are made in Integrations).
Route::middleware(['api-token', 'throttle:120,1'])->name('api.')->group(function () {
    Route::get('/invoices', [ApiController::class, 'invoices'])->name('invoices');
    Route::post('/invoices', [ApiController::class, 'createInvoice'])->middleware('api-write')->name('invoices.create');
    Route::get('/invoices/{id}', [ApiController::class, 'invoice'])->whereNumber('id')->name('invoice');
    Route::get('/invoices/{id}/pdf', [ApiController::class, 'invoicePdf'])->whereNumber('id')->name('invoice.pdf');
    Route::get('/contractors', [ApiController::class, 'contractors'])->name('contractors');
    Route::get('/products', [ApiController::class, 'products'])->name('products');
    Route::get('/purchases', [ApiController::class, 'purchases'])->name('purchases');
});
