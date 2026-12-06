<?php

namespace App\Services\IsoCatalog;

use App\Models\FlinkISO\IsoAuditLog;
use App\Models\IsoCatalogStandard;
use App\Models\IsoCatalogVersion;
use App\Models\IsoCatalogVersionComment;
use App\User;
use Database\Seeders\M12\CatalogPublishSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * M12.8 catalog version lifecycle: draft -> review -> published -> retired.
 *
 * Published snapshots remain immutable (M12.1 ImmutableOncePublished trait).
 * Retiring only changes lifecycle status through a direct status update; the
 * snapshot and content hash are never rewritten. Cache invalidation reuses the
 * M12.1 CatalogCache stamp.
 */
class CatalogVersionService
{
    public function createDraft(IsoCatalogStandard $standard, User $actor, ?string $note = null): IsoCatalogVersion
    {
        Gate::forUser($actor)->authorize('admin_iso_catalog_manage');

        return DB::transaction(function () use ($standard, $actor, $note) {
            $versionNo = (int) IsoCatalogVersion::where('standard_id', $standard->id)->max('version_no') + 1;
            if ($versionNo < 1) $versionNo = 1;

            $version = IsoCatalogVersion::create([
                'standard_id' => $standard->id,
                'version_no' => $versionNo,
                'status' => 'draft',
                'snapshot' => [],
                'content_hash' => null,
                'created_by' => $actor->getAuthIdentifier(),
            ]);

            if ($note !== null && trim($note) !== '') {
                $this->recordComment($version, $actor, 'comment', $note);
            }

            $this->audit($actor, 'catalog.version.draft_created', $version->id, null, [
                'version_id' => $version->id,
                'version_no' => $versionNo,
                'standard_code' => $standard->code,
            ]);

            return $version->fresh();
        });
    }

    public function publish(IsoCatalogVersion $version, User $publisher, User $confirmer, ?string $note = null): IsoCatalogVersion
    {
        Gate::forUser($publisher)->authorize('admin_iso_catalog_publish');
        Gate::forUser($confirmer)->authorize('admin_iso_catalog_publish');

        if ($publisher->is($confirmer)) {
            throw new AuthorizationException('Catalog publication requires a second authorized administrator.');
        }
        if (!in_array($version->status, ['draft', 'returned'], true)) {
            throw ValidationException::withMessages(['version' => __('flinkiso_catalog.publish_only_draft')]);
        }

        return DB::transaction(function () use ($version, $publisher, $confirmer, $note) {
            $version = IsoCatalogVersion::whereKey($version->id)->lockForUpdate()->firstOrFail();
            $standard = IsoCatalogStandard::whereKey($version->standard_id)->firstOrFail();

            $snapshot = app(CatalogPublishSeeder::class)->snapshot($standard, (int) $version->version_no, (int) $version->id);
            $hash = hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            $version->fill([
                'status' => 'published',
                'snapshot' => $snapshot,
                'content_hash' => $hash,
                'published_by' => $publisher->getAuthIdentifier(),
                'confirmed_by' => $confirmer->getAuthIdentifier(),
                'published_at' => now(),
            ])->save();

            // Newly authored fields become active at publish time (M12.1 working-copy rule).
            DB::table('iso_catalog_fields')
                ->where(function ($q) use ($standard) {
                    $q->where('standard_code', $standard->code)->orWhere('module_key', 'ALL');
                })
                ->where('status', 'proposed')
                ->update(['status' => 'active', 'introduced_in_version_id' => $version->id, 'updated_at' => now()]);

            if ($note !== null && trim($note) !== '') {
                $this->recordComment($version, $publisher, 'comment', $note);
            }

            $this->audit($publisher, 'catalog.version.published', $version->id, ['status' => 'draft'], [
                'version_id' => $version->id,
                'version_no' => $version->version_no,
                'content_hash' => $hash,
                'confirmed_by' => $confirmer->getAuthIdentifier(),
            ]);

            app(CatalogCache::class)->bump();

            return $version->fresh();
        });
    }

    public function retire(IsoCatalogVersion $version, User $actor, ?string $reason = null): IsoCatalogVersion
    {
        Gate::forUser($actor)->authorize('admin_iso_catalog_publish');

        if ($version->status !== 'published') {
            throw ValidationException::withMessages(['version' => __('flinkiso_catalog.retire_only_published')]);
        }

        return DB::transaction(function () use ($version, $actor, $reason) {
            $version = IsoCatalogVersion::whereKey($version->id)->lockForUpdate()->firstOrFail();

            // The M12.1 immutability guard rejects any model update once published.
            // Retirement is a lifecycle transition, not a snapshot mutation, so the
            // status column is updated directly and snapshot/content_hash stay intact.
            DB::table('iso_catalog_versions')->where('id', $version->id)->update([
                'status' => 'retired',
                'updated_at' => now(),
            ]);

            $this->audit($actor, 'catalog.version.retired', $version->id, ['status' => 'published'], [
                'version_id' => $version->id,
                'version_no' => $version->version_no,
                'content_hash' => $version->content_hash,
                'reason' => $reason,
            ]);

            app(CatalogCache::class)->bump();

            return $version->fresh();
        });
    }

    public function addComment(IsoCatalogVersion $version, User $actor, string $action, string $comment): IsoCatalogVersionComment
    {
        Gate::forUser($actor)->authorize('admin_iso_catalog_review');

        $action = $action === 'return' ? 'return' : 'comment';

        return DB::transaction(function () use ($version, $actor, $action, $comment) {
            $record = $this->recordComment($version, $actor, $action, $comment);

            if ($action === 'return') {
                if (!in_array($version->status, ['draft', 'returned'], true)) {
                    throw ValidationException::withMessages(['version' => __('flinkiso_catalog.return_only_draft')]);
                }
                $version->status = 'returned';
                $version->save();
                $this->audit($actor, 'catalog.version.returned', $version->id, ['status' => 'draft'], [
                    'version_id' => $version->id,
                    'comment_id' => $record->id,
                ]);
            }

            return $record;
        });
    }

    /** Internal note writer used by lifecycle transitions; callers already authorized. */
    private function recordComment(IsoCatalogVersion $version, User $actor, string $action, string $comment): IsoCatalogVersionComment
    {
        return IsoCatalogVersionComment::create([
            'version_id' => $version->id,
            'user_id' => $actor->getAuthIdentifier(),
            'action' => $action,
            'comment' => trim($comment),
        ]);
    }

    private function audit(User $actor, string $event, int $versionId, ?array $before, array $after): void
    {
        IsoAuditLog::create([
            'organisation_id' => null,
            'actor_id' => $actor->getAuthIdentifier(),
            'event' => $event,
            'auditable_type' => IsoCatalogVersion::class,
            'auditable_id' => $versionId,
            'before_state' => $before,
            'after_state' => $after,
            'reason' => null,
            'ip' => null,
            'created_at' => now(),
        ]);
    }
}
