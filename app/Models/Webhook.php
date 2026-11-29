<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $company_id
 * @property string $url
 * @property string $secret
 * @property list<string> $events
 * @property bool $active
 * @property Carbon|null $last_delivery_at
 * @property int|null $last_status
 * @property string|null $last_error
 */
class Webhook extends Model
{
    /** What can be subscribed to. */
    public const EVENTS = ['invoice.accepted', 'invoice.rejected', 'payment.recorded', 'purchase.received'];

    /** @var list<string> */
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'events' => 'array', 'active' => 'boolean', 'last_delivery_at' => 'datetime'];
    }
}
