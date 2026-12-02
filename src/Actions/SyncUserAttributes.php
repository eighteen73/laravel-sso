<?php

namespace Eighteen73\SSO\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Copies provider claims to the user model's columns, as set in sso.attribute_map.
 * Used at sign-in and when revalidation refreshes the claims.
 */
class SyncUserAttributes
{
    /**
     * @param  array<string, mixed>  $claims  OIDC claims, as returned by the userinfo endpoint
     */
    public function sync(object $user, array $claims): void
    {
        if (! $user instanceof Model || ! config('sso.sync_attributes_on_login', true)) {
            return;
        }

        $attributeMap = config('sso.attribute_map', []);

        if (empty($attributeMap)) {
            return;
        }

        $updates = [];
        $table = $user->getTable();

        foreach ($attributeMap as $column => $claimKey) {
            if (! Schema::hasColumn($table, $column) || ! $user->isFillable($column)) {
                continue;
            }

            // 'avatar' is Socialite's name for the picture claim; 'name' falls back to the username
            $value = match ($claimKey) {
                'avatar' => $claims['picture'] ?? null,
                'name' => $claims['name'] ?? $claims['username'] ?? null,
                default => $claims[$claimKey] ?? null,
            };

            if ($value !== null && $user->{$column} !== $value) {
                $updates[$column] = $value;
            }
        }

        if (! empty($updates)) {
            $user->fill($updates)->save();
        }
    }
}
