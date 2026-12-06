<?php
namespace App\Repositories\FlinkISO\Contracts;
use App\Models\IsoCatalogVersion;
interface CatalogRepositoryInterface
{
    public function publishedVersion(): ?IsoCatalogVersion;
    public function versionSnapshot(int $catalogVersionId): array;
    public function workingDraft(): IsoCatalogVersion;
    public function publishDraft(string $version, int $actorId): IsoCatalogVersion;
    public function retireVersion(int $id, int $actorId): void;
}
