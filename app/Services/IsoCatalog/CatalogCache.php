<?php

namespace App\Services\IsoCatalog;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Driver-neutral cache invalidation: old generations become unreachable on bump. */
class CatalogCache
{
    public function stamp(): string
    {
        return Cache::rememberForever('iso_catalog.stamp', fn () => (string) Str::uuid());
    }

    public function bump(): void
    {
        Cache::forever('iso_catalog.stamp', (string) Str::uuid());
    }

    public function remember(string $key, Closure $resolver, int $seconds = 3600)
    {
        return Cache::remember('iso_catalog.'.$this->stamp().'.'.$key, $seconds, $resolver);
    }
}
