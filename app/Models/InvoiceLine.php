<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $invoice_id
 * @property int $position
 * @property string $name
 * @property string|null $unit
 * @property string $quantity
 * @property string $unit_net_price
 * @property string $vat_rate
 * @property string|null $gtu
 * @property int|null $product_id
 */
#[Fillable(['position', 'name', 'unit', 'quantity', 'unit_net_price', 'vat_rate', 'gtu', 'product_id'])]
class InvoiceLine extends Model
{
    /** What a copy of a line keeps (a correction, a duplicate, a final invoice). */
    public const COPIED = ['position', 'name', 'unit', 'quantity', 'unit_net_price', 'vat_rate', 'gtu', 'product_id'];

    public $timestamps = false;

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
