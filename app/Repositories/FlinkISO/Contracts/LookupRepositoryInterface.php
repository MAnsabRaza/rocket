<?php
namespace App\Repositories\FlinkISO\Contracts;
use Illuminate\Support\Collection;
interface LookupRepositoryInterface
{
    public function activeValues(string $setKey, ?string $locale = null): Collection;
    public function sets(): Collection;
    public function deactivateValue(int $id, int $actorId): void;
}
