<?php
namespace App\Models\Concerns;

trait ImmutableOncePublished
{
    public static function bootImmutableOncePublished(): void
    {
        static::updating(function ($model): void {
            if ($model->getOriginal('status') === 'published') throw new \DomainException('Published catalog versions are immutable.');
        });
        static::deleting(function ($model): void {
            if ($model->status === 'published') throw new \DomainException('Published catalog versions cannot be deleted.');
        });
    }
}
