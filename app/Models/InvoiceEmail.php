<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $company_id
 * @property int $invoice_id
 * @property string $to
 * @property string $subject
 * @property string $kind
 * @property Carbon $created_at
 */
class InvoiceEmail extends Model
{
    /** @var list<string> */
    protected $guarded = [];

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
