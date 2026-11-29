<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $company_id
 * @property string $name
 * @property string $token_hash
 * @property string $prefix
 * @property bool $can_write
 * @property Carbon|null $last_used_at
 */
class ApiToken extends Model
{
    /** @var list<string> */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = ['last_used_at' => 'datetime', 'can_write' => 'boolean'];

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Makes a token for a company. The plain text is returned once and is not kept: only its hash is stored.
     *
     * @return array{token: ApiToken, plain: string}
     */
    public static function issue(Company $company, string $name, bool $canWrite = false): array
    {
        $plain = 'ksef_'.Str::random(40);
        $token = new self(['name' => $name, 'token_hash' => self::hash($plain), 'prefix' => substr($plain, 0, 10), 'can_write' => $canWrite]);
        $token->company_id = $company->id;
        $token->save();

        return ['token' => $token, 'plain' => $plain];
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }
}
