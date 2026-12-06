<?php

namespace App\Services\IsoCatalog;

use Illuminate\Support\Facades\Cache;

/** In-memory + Laravel cache for compiled condition ASTs. */
class ConditionCache
{
    private const PREFIX = 'flinkiso.condition.';
    /** @var array<string,array<string,mixed>> */
    private array $memory = [];

    /** @return array<string,mixed> */
    public function compiled(string $expression, callable $compiler): array
    {
        $key = sha1(trim($expression));
        if (isset($this->memory[$key])) return $this->memory[$key];

        // Local process cache first; Laravel cache is shared across workers when available.
        $cacheKey = self::PREFIX . $key;
        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) return $this->memory[$key] = $cached;
        } catch (\Throwable $e) { /* fall through */ }

        $ast = $compiler(trim($expression));
        $this->memory[$key] = $ast;
        try { Cache::forever($cacheKey, $ast); } catch (\Throwable $e) { /* in-memory is enough */ }
        return $ast;
    }

    public function forget(string $expression): void
    {
        $key = sha1(trim($expression));
        unset($this->memory[$key]);
        try { Cache::forget(self::PREFIX . $key); } catch (\Throwable $e) {}
    }

    public function flush(): void
    {
        $this->memory = [];
        try { Cache::clear(); } catch (\Throwable $e) { /* noop */ }
    }

    /** Catalog changed: invalidate compiled expressions. */
    public function invalidateCatalog(): void { $this->flush(); }
}
