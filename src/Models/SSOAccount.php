<?php

namespace Eighteen73\SSO\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $provider
 * @property string $provider_id
 * @property string|null $token
 * @property string|null $refresh_token
 * @property Carbon|null $expires_at
 * @property array<string, mixed>|null $claims
 * @property Carbon|null $validated_at
 * @property-read Model|null $user
 */
class SSOAccount extends Model
{
    protected $table = 'sso_accounts';

    protected $fillable = [
        'user_id',
        'provider',
        'provider_id',
        'token',
        'refresh_token',
        'expires_at',
        'claims',
        'validated_at',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'validated_at' => 'datetime',
        'claims' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model', User::class));
    }
}
