<?php

namespace App\Services;

use App\Models\CatalogService;

/**
 * Which services are domains or hosting. A catalog service says so itself (its `tracks` field); legacy line kinds
 * from before the catalog existed ("domain", "hosting") are recognised too. Both "Domain Registration" and the old
 * "domain" therefore mean the same thing, for the renewals list and for the expense categories.
 */
class ServiceKinds
{
    private static ?array $tracks = null;

    /** 'domain' | 'hosting' | null: does an item of this kind need its domain/hosting details recorded? */
    public static function track(?string $kind): ?string
    {
        $key = mb_strtolower(trim((string) $kind));
        if ($key === '') {
            return null;
        }
        self::$tracks ??= CatalogService::all()->mapWithKeys(fn ($c) => [mb_strtolower(trim($c->name)) => $c->tracks])->all();
        if (array_key_exists($key, self::$tracks)) {
            return self::$tracks[$key] ?: null;
        }

        return self::guess($key);
    }

    /** One name for the same kind of cost, so the expense chart does not split "Domain Registration" and "domain". */
    public static function category(?string $kind): string
    {
        $key = mb_strtolower(trim((string) $kind));
        if ($key === '') {
            return 'other';
        }

        return self::track($key) ?? ['website' => 'website development', 'images' => 'image resizing & logo changes', 'addon' => 'add-on'][$key] ?? $key;
    }

    /** Used by the migration for existing catalog rows and for kinds that are not in the catalog. */
    public static function guess(string $key): ?string
    {
        return str_contains($key, 'domain') ? 'domain' : (str_contains($key, 'hosting') || str_contains($key, 'server') ? 'hosting' : null);
    }

    public static function forget(): void
    {
        self::$tracks = null;
    }
}
