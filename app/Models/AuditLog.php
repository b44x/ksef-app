<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One line of the audit log.
 *
 * @property int $id
 * @property int|null $company_id
 * @property string|null $user_name
 * @property string $event
 * @property string|null $subject
 * @property array<string, mixed>|null $context
 * @property Carbon $created_at
 */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['context' => 'array'];
    }
}
