<?php
namespace App\Repositories\FlinkISO\Contracts;
use App\Models\IsoCatalogField;
use Illuminate\Support\Collection;
interface FieldRepositoryInterface
{
    public function forModuleEdition(int $moduleId, int $editionId, ?int $catalogVersionId = null): Collection;
    public function findByKey(string $technicalKey): ?IsoCatalogField;
    public function commonFields(): Collection;
    public function updateDefinition(int $id, array $attributes, int $actorId): IsoCatalogField;
    public function retire(int $id, int $actorId): void;
}
