<?php

namespace App\Services\IsoOverlay;

use App\Models\IsoOverlay;
use App\Models\IsoOverlayAssignment;
use App\Models\IsoOverlayAuditLog;
use App\Models\IsoOverlayItem;
use App\Models\IsoOverlayVersion;
use App\Models\IsoContentWorkflow;
use App\Models\IsoContentChecklist;
use App\Models\IsoContentKpi;
use App\Models\IsoContentRisk;
use App\Models\IsoContentForm;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * M8 ISO Overlay Template Engine. Every operation on overlays goes through this
 * service, so the admin screens and the API share one set of rules, and every
 * change is written to the audit log in the same transaction as the change.
 *
 * Overlay details (name, description, framework label, FlinkISO standard) are
 * recorded in each version (meta) and covered by its content hash, so they are
 * as immutable as the items once the version is published. They are changed only
 * in a draft; the overlay record shows the details of one version (detailsVersion).
 */
class OverlayService
{
    public const FLINKISO_CONNECTION = 'flinkiso';

    // ---------------------------------------------------------------- overlays

    public function createOverlay(array $attrs, ?int $userId = null): IsoOverlay
    {
        $errors = [];
        $code = trim((string)($attrs['code'] ?? ''));

        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{1,63}$/', $code)) {
            $errors[] = 'Code must be 2 to 64 characters: letters, digits, dot, dash or underscore.';
        } elseif (IsoOverlay::where('code', $code)->exists()) {
            $errors[] = "Code {$code} is already in use.";
        }

        // Blank optional languages arrive as null (ConvertEmptyStringsToNull); drop them before checking.
        $errors = array_merge($errors, $this->labelErrors($this->cleanLabel($attrs['name'] ?? []), 'Name'));

        if (!empty($attrs['flinkiso_standard_id']) && !$this->flinkisoRecordExists('standards', $attrs['flinkiso_standard_id'])) {
            $errors[] = 'The selected FlinkISO standard does not exist.';
        }
        $errors = array_merge($errors, $this->frameworkLabelErrors($attrs['framework_label'] ?? null));

        if ($errors) {
            throw new OverlayException('Overlay not created.', $errors);
        }

        $details = IsoOverlayVersion::canonicalMeta([
            'name' => $attrs['name'] ?? [],
            'description' => $attrs['description'] ?? null,
            'flinkiso_standard_id' => $attrs['flinkiso_standard_id'] ?? null,
            'framework_label' => $attrs['framework_label'] ?? null,
        ]);

        return DB::transaction(function () use ($attrs, $code, $details, $userId) {
            $overlay = IsoOverlay::create($details + [
                'code' => $code,
                'is_active' => false,
                'created_by' => $userId,
            ]);

            $version = IsoOverlayVersion::create([
                'overlay_id' => $overlay->id,
                'version_no' => 1,
                'edition' => $attrs['edition'] ?? null,
                'meta' => $details,
                'status' => IsoOverlayVersion::DRAFT,
                'change_note' => $attrs['change_note'] ?? null,
                'created_by' => $userId,
            ]);

            $this->audit('overlay_created', $overlay, $version, $userId, null, null, ['code' => $code]);

            return $overlay->fresh();
        });
    }

    /**
     * Change the overlay details. They belong to a version, so the change is made in
     * the overlay's draft version; with no draft, it is refused. Published and
     * archived versions keep the details they were published with.
     */
    public function updateOverlay(IsoOverlay $overlay, array $attrs, ?int $userId = null): IsoOverlay
    {
        $errors = [];
        $changes = [];

        if (array_key_exists('name', $attrs)) {
            $errors = array_merge($errors, $this->labelErrors($this->cleanLabel($attrs['name'] ?? []), 'Name'));
            $changes['name'] = $this->cleanLabel($attrs['name'] ?? []);
        }
        if (array_key_exists('description', $attrs)) {
            $changes['description'] = $attrs['description'] === null ? null : $this->cleanLabel($attrs['description']);
        }
        if (array_key_exists('framework_label', $attrs)) {
            $errors = array_merge($errors, $this->frameworkLabelErrors($attrs['framework_label']));
            $changes['framework_label'] = $attrs['framework_label'];
        }
        if (array_key_exists('flinkiso_standard_id', $attrs)) {
            if (!empty($attrs['flinkiso_standard_id']) && !$this->flinkisoRecordExists('standards', $attrs['flinkiso_standard_id'])) {
                $errors[] = 'The selected FlinkISO standard does not exist.';
            }
            $changes['flinkiso_standard_id'] = $attrs['flinkiso_standard_id'] ?: null;
        }

        if ($errors) {
            throw new OverlayException('Overlay not updated.', $errors);
        }

        return DB::transaction(function () use ($overlay, $changes, $userId) {
            $lockedOverlay = IsoOverlay::whereKey($overlay->id)->lockForUpdate()->firstOrFail();
            $draft = IsoOverlayVersion::where('overlay_id', $lockedOverlay->id)
                ->where('status', IsoOverlayVersion::DRAFT)->orderByDesc('version_no')->lockForUpdate()->first();
            if (!$draft) {
                throw new OverlayException('Overlay details not changed.', [
                    'The overlay details are part of each published version and cannot be changed after publication. '
                    . 'Create a new version, change the details in that draft, and publish it.',
                ]);
            }
            $draft->fill(['meta' => IsoOverlayVersion::canonicalMeta(array_merge($this->detailsOf($draft), $changes))])->save();
            $this->syncOverlayDetails($lockedOverlay);
            $this->audit('details_updated', $lockedOverlay, $draft, $userId, null, null,
                ['version_no' => (int)$draft->version_no, 'fields' => array_keys($changes)]);

            return $lockedOverlay->fresh();
        });
    }

    // ---------------------------------------------------------------- drafts

    public function updateDraft(IsoOverlayVersion $version, array $attrs, ?int $userId = null): IsoOverlayVersion
    {
        return DB::transaction(function () use ($version, $attrs, $userId) {
            [$overlay, $lockedVersion] = $this->lockOverlayVersion($version->id);
            $this->assertDraft($lockedVersion);
            $lockedVersion->fill(array_intersect_key($attrs, array_flip(['edition', 'change_note'])))->save();
            $this->audit('draft_updated', $overlay, $lockedVersion, $userId);
            return $lockedVersion->fresh();
        });
    }

    public function addItem(IsoOverlayVersion $version, array $attrs, ?int $userId = null): IsoOverlayItem
    {
        return DB::transaction(function () use ($version, $attrs, $userId) {
            [$overlay, $lockedVersion] = $this->lockOverlayVersion($version->id);
            $this->assertDraft($lockedVersion);
            $row = $this->normaliseItem($attrs);
            $errors = $this->itemErrors($row);
            $lockedVersion->items()->lockForUpdate()->get();
            if (IsoOverlayItem::where('version_id', $lockedVersion->id)->where('type', $row['type'])->where('key', $row['key'])->exists()) {
                $errors[] = "An item of type {$row['type']} with key {$row['key']} already exists in this version.";
            }
            if ($errors) throw new OverlayException('Item not added.', $errors);

            $item = IsoOverlayItem::create($row + ['version_id' => $lockedVersion->id]);
            $this->audit('item_added', $overlay, $lockedVersion, $userId, null, null, ['type' => $row['type'], 'key' => $row['key']]);
            return $item;
        });
    }

    public function updateItem(IsoOverlayItem $item, array $attrs, ?int $userId = null): IsoOverlayItem
    {
        return DB::transaction(function () use ($item, $attrs, $userId) {
            [$overlay, $version] = $this->lockOverlayVersion($item->version_id);
            $this->assertDraft($version);
            $lockedItem = IsoOverlayItem::where('version_id', $version->id)->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $row = $this->normaliseItem(array_merge($lockedItem->only(['type', 'key', 'parent_key', 'ref_id', 'label', 'sort_order', 'data']), $attrs));
            $errors = $this->itemErrors($row);
            $clash = IsoOverlayItem::where('version_id', $version->id)->where('type', $row['type'])->where('key', $row['key'])
                ->where('id', '!=', $lockedItem->id)->exists();
            if ($clash) $errors[] = "An item of type {$row['type']} with key {$row['key']} already exists in this version.";
            if ($errors) throw new OverlayException('Item not updated.', $errors);

            $lockedItem->fill($row)->save();
            $this->audit('item_updated', $overlay, $version, $userId, null, null, ['type' => $row['type'], 'key' => $row['key']]);
            return $lockedItem->fresh();
        });
    }

    public function removeItem(IsoOverlayItem $item, ?int $userId = null): void
    {
        DB::transaction(function () use ($item, $userId) {
            [$overlay, $version] = $this->lockOverlayVersion($item->version_id);
            $this->assertDraft($version);
            $lockedItem = IsoOverlayItem::where('version_id', $version->id)->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $meta = ['type' => $lockedItem->type, 'key' => $lockedItem->key];
            $lockedItem->delete();
            $this->audit('item_removed', $overlay, $version, $userId, null, null, $meta);
        });
    }

    public function deleteDraft(IsoOverlayVersion $version, ?int $userId = null): void
    {
        DB::transaction(function () use ($version, $userId) {
            [$overlay, $lockedVersion] = $this->lockOverlayVersion($version->id);
            $this->assertDraft($lockedVersion);
            if ($overlay->versions()->count() === 1) {
                throw new OverlayException('The only version of an overlay cannot be deleted.');
            }
            $versionNo = $lockedVersion->version_no;
            foreach ($lockedVersion->items()->lockForUpdate()->get() as $item) {
                $item->delete();
            }
            $lockedVersion->delete();
            $this->audit('draft_deleted', $overlay, null, $userId, null, null, ['version_no' => $versionNo]);
        });
    }

    // ---------------------------------------------------------------- lifecycle

    /**
     * Every problem that would stop this version being published.
     */
    public function validateVersion(IsoOverlayVersion $version): array
    {
        $errors = [];
        $items = $version->items()->get();

        if ($items->isEmpty()) {
            $errors[] = 'A version needs at least one item before it can be published.';
        }
        if (!$version->hasRecordedDetails()) {
            $errors[] = 'The version has no overlay details recorded. Save the overlay details for this draft first.';
        } else {
            $errors = array_merge($errors, $this->labelErrors($version->meta['name'] ?? null, 'Overlay name'));
        }

        $keys = [];
        foreach ($items as $item) {
            $keys[$item->key] = true;
        }

        foreach ($items as $item) {
            $row = $item->only(['type', 'key', 'parent_key', 'ref_source', 'ref_table', 'ref_id', 'label', 'sort_order', 'data']);
            foreach ($this->itemErrors($row) as $error) {
                $errors[] = "{$item->type}/{$item->key}: {$error}";
            }
            if ($item->parent_key !== null && $item->parent_key !== '' && !isset($keys[$item->parent_key])) {
                $errors[] = "{$item->type}/{$item->key}: parent key {$item->parent_key} is not in this version.";
            }
        }

        return $errors;
    }

    public function publish(IsoOverlayVersion $version, ?int $userId = null): IsoOverlayVersion
    {
        return DB::transaction(function () use ($version, $userId) {
            [$overlay, $v] = $this->lockOverlayVersion($version->id);
            $this->assertDraft($v);
            $v->items()->lockForUpdate()->get();

            // Lock and capture referenced library rows before validation so a
            // concurrent edit/deactivation/delete is serialized with publish.
            // The importer takes the same aggregate-first lock order.
            $this->pinLibrarySnapshots($v);
            $errors = $this->validateVersion($v);
            if ($errors) {
                throw new OverlayException('Version not published.', $errors);
            }

            // Use a locking/current read for the canonical rows. A plain SELECT
            // can reuse an older InnoDB repeatable-read snapshot after waiting
            // for a concurrent draft edit to release the aggregate locks.
            $hash = $this->contentHash($v, IsoOverlayVersion::HASH_SCHEME, true);
            $v->fill([
                'status' => IsoOverlayVersion::PUBLISHED,
                'content_hash' => $hash,
                'hash_scheme' => IsoOverlayVersion::HASH_SCHEME,
                'published_at' => now(),
                'published_by' => $userId,
            ])->save();

            $this->syncOverlayDetails($overlay);
            $this->audit('published', $overlay, $v, $userId, null, $hash, ['hash_scheme' => IsoOverlayVersion::HASH_SCHEME]);

            return $v->fresh();
        });
    }

    /**
     * Copy a published or archived version into a new draft of the same overlay.
     */
    public function newVersion(IsoOverlay $overlay, ?IsoOverlayVersion $source = null, ?int $userId = null): IsoOverlayVersion
    {
        return DB::transaction(function () use ($overlay, $source, $userId) {
            $lockedOverlay = IsoOverlay::whereKey($overlay->id)->lockForUpdate()->firstOrFail();
            $sourceVersion = $source
                ? IsoOverlayVersion::where('overlay_id', $lockedOverlay->id)->whereKey($source->id)->lockForUpdate()->first()
                : IsoOverlayVersion::where('overlay_id', $lockedOverlay->id)->where('status', '!=', IsoOverlayVersion::DRAFT)
                    ->orderByDesc('version_no')->lockForUpdate()->first();
            if (!$sourceVersion) {
                throw new OverlayException('A published version of this overlay is needed to start a new version.');
            }
            if ($sourceVersion->isDraft()) {
                throw new OverlayException('A new version is copied from a published or archived version, not from a draft.');
            }
            if (IsoOverlayVersion::where('overlay_id', $lockedOverlay->id)->where('status', IsoOverlayVersion::DRAFT)->lockForUpdate()->first()) {
                throw new OverlayException('This overlay already has a draft version. Publish or delete it first.');
            }
            $sourceVersion->items()->lockForUpdate()->get();
            $this->assertIntegrity($sourceVersion);

            $next = (int)$lockedOverlay->versions()->max('version_no') + 1;
            $draft = IsoOverlayVersion::create([
                'overlay_id' => $lockedOverlay->id,
                'version_no' => $next,
                'edition' => $sourceVersion->edition,
                'meta' => IsoOverlayVersion::canonicalMeta($this->detailsOf($sourceVersion)),
                'status' => IsoOverlayVersion::DRAFT,
                'parent_version_id' => $sourceVersion->id,
                'created_by' => $userId,
            ]);
            $this->copyItems($sourceVersion, $draft);
            $this->audit('version_created', $lockedOverlay, $draft, $userId, $sourceVersion->content_hash, null, ['from_version_no' => $sourceVersion->version_no]);

            return $draft->fresh();
        });
    }

    /**
     * Copy a published or archived version into a new overlay as its version 1 draft.
     */
    public function cloneOverlay(IsoOverlayVersion $source, string $newCode, array $name, ?int $userId = null): IsoOverlay
    {
        return DB::transaction(function () use ($source, $newCode, $name, $userId) {
            [$origin, $lockedSource] = $this->lockOverlayVersion($source->id);
            if ($lockedSource->isDraft()) {
                throw new OverlayException('Only a published or archived version can be cloned.');
            }
            $lockedSource->items()->lockForUpdate()->get();
            $this->assertIntegrity($lockedSource);
            $details = $this->detailsOf($lockedSource);
            $clone = $this->createOverlay([
                'code' => $newCode,
                'name' => $name,
                'description' => $details['description'],
                'flinkiso_standard_id' => $details['flinkiso_standard_id'],
                'framework_label' => $details['framework_label'],
                'edition' => $source->edition,
            ], $userId);

            $draft = $clone->versions()->first();
            $draft->fill(['parent_version_id' => $lockedSource->id])->save();
            $this->copyItems($lockedSource, $draft);
            $this->audit('cloned', $clone, $draft, $userId, $lockedSource->content_hash, null, ['from_overlay' => $origin->code, 'from_version_no' => $lockedSource->version_no]);

            return $clone->fresh();
        });
    }

    public function activate(IsoOverlay $overlay, IsoOverlayVersion $version, ?int $userId = null): IsoOverlay
    {
        return DB::transaction(function () use ($overlay, $version, $userId) {
            $o = IsoOverlay::where('id', $overlay->id)->lockForUpdate()->firstOrFail();
            $v = IsoOverlayVersion::where('overlay_id', $o->id)->whereKey($version->id)->lockForUpdate()->firstOrFail();
            $v->items()->lockForUpdate()->get();

            $this->assertPublishedOf($o, $v);
            $this->assertIntegrity($v);

            $before = $o->current_version_id;
            $o->fill(['current_version_id' => $v->id, 'is_active' => true])->save();
            $this->syncOverlayDetails($o);
            $this->audit('activated', $o, $v, $userId, null, $v->content_hash, ['previous_version_id' => $before]);

            return $o->fresh();
        });
    }

    public function deactivate(IsoOverlay $overlay, ?int $userId = null): IsoOverlay
    {
        return DB::transaction(function () use ($overlay, $userId) {
            $lockedOverlay = IsoOverlay::whereKey($overlay->id)->lockForUpdate()->firstOrFail();
            $current = $lockedOverlay->current_version_id
                ? IsoOverlayVersion::where('overlay_id', $lockedOverlay->id)->whereKey($lockedOverlay->current_version_id)->lockForUpdate()->first()
                : null;
            $lockedOverlay->fill(['is_active' => false])->save();
            $this->audit('deactivated', $lockedOverlay, $current, $userId);

            return $lockedOverlay->fresh();
        });
    }

    /**
     * Point the overlay back at an earlier published version. No version is changed.
     */
    public function rollback(IsoOverlay $overlay, IsoOverlayVersion $target, ?int $userId = null): IsoOverlay
    {
        return DB::transaction(function () use ($overlay, $target, $userId) {
            $o = IsoOverlay::where('id', $overlay->id)->lockForUpdate()->firstOrFail();
            $currentId = $o->current_version_id;
            $ids = array_values(array_unique(array_filter([$target->id, $currentId])));
            sort($ids, SORT_NUMERIC);
            $lockedVersions = [];
            foreach ($ids as $id) {
                $lockedVersions[$id] = IsoOverlayVersion::where('overlay_id', $o->id)->whereKey($id)->lockForUpdate()->firstOrFail();
            }
            $t = $lockedVersions[$target->id] ?? null;
            $current = $currentId ? ($lockedVersions[$currentId] ?? null) : null;
            if (!$t) throw new OverlayException('Rollback target not found for this overlay.');
            foreach ($lockedVersions as $lockedVersion) {
                $lockedVersion->items()->lockForUpdate()->get();
            }

            $this->assertPublishedOf($o, $t);
            $this->assertIntegrity($t);

            if (!$current) {
                throw new OverlayException('The overlay has no current version to roll back from.');
            }
            if ((int)$t->version_no >= (int)$current->version_no) {
                throw new OverlayException('Rollback targets an earlier version than the current one.');
            }

            $o->fill(['current_version_id' => $t->id])->save();
            $this->syncOverlayDetails($o);
            $this->audit('rolled_back', $o, $t, $userId, $current->content_hash, $t->content_hash,
                ['from_version_no' => $current->version_no, 'to_version_no' => $t->version_no]);

            return $o->fresh();
        });
    }

    public function archive(IsoOverlayVersion $version, ?int $userId = null): IsoOverlayVersion
    {
        return DB::transaction(function () use ($version, $userId) {
            [$overlay, $v] = $this->lockOverlayVersion($version->id);
            $v->items()->lockForUpdate()->get();

            if ($v->status !== IsoOverlayVersion::PUBLISHED) {
                throw new OverlayException('Only a published version can be archived.');
            }
            $this->assertIntegrity($v);
            if ((int)$overlay->current_version_id === (int)$v->id) {
                throw new OverlayException('The current version cannot be archived. Activate or roll back to another version first.');
            }

            $v->fill(['status' => IsoOverlayVersion::ARCHIVED, 'archived_at' => now(), 'archived_by' => $userId])->save();
            $this->audit('archived', $overlay, $v, $userId, $v->content_hash, $v->content_hash);

            return $v->fresh();
        });
    }

    /**
     * Exceptional quarantine for the known unrecoverable M8 test overlay.
     * This deliberately does not rewrite hashes, version content, or items.
     * It refuses to proceed if any assignment or draft exists.
     */
    public function exceptionallyArchiveM8TestOverlay(string $code, string $reason, string $actor): array
    {
        if ($code !== 'm8-staging-test') {
            throw new OverlayException('Exceptional archive refused.', ['This procedure is restricted to m8-staging-test.']);
        }
        if (trim($reason) === '' || trim($actor) === '') {
            throw new OverlayException('Exceptional archive refused.', ['An audit reason and operator identity are required.']);
        }

        return DB::transaction(function () use ($code, $reason, $actor) {
            $overlay = IsoOverlay::where('code', $code)->lockForUpdate()->firstOrFail();
            $assignments = IsoOverlayAssignment::where('overlay_id', $overlay->id)->orderBy('id')->lockForUpdate()->get();
            if ($assignments->isNotEmpty()) {
                $refs = $assignments->map(fn (IsoOverlayAssignment $assignment) =>
                    $assignment->target_type . ':' . $assignment->target_ref . ($assignment->is_active ? ' (active)' : ' (inactive)')
                )->all();
                throw new OverlayException('Exceptional archive refused: operational dependencies exist.', $refs);
            }

            $versions = IsoOverlayVersion::where('overlay_id', $overlay->id)->orderBy('id')->lockForUpdate()->get();
            if ($versions->contains(fn (IsoOverlayVersion $version) => $version->status === IsoOverlayVersion::DRAFT)) {
                throw new OverlayException('Exceptional archive refused: a draft version exists.', ['Draft versions are not part of this historical quarantine procedure.']);
            }
            if ($versions->contains(fn (IsoOverlayVersion $version) => !in_array($version->status, [IsoOverlayVersion::PUBLISHED, IsoOverlayVersion::ARCHIVED], true))) {
                throw new OverlayException('Exceptional archive refused: unsupported version state exists.');
            }
            $published = $versions->where('status', IsoOverlayVersion::PUBLISHED)->values();
            $previouslyArchivedIds = $versions->where('status', IsoOverlayVersion::ARCHIVED)->pluck('id')->all();
            if ($published->isEmpty()) {
                throw new OverlayException('Exceptional archive refused: no published versions remain to archive.');
            }

            $itemsByVersion = [];
            foreach ($versions as $version) {
                $itemsByVersion[$version->id] = $version->items()->orderBy('id')->lockForUpdate()->get();
            }

            $integrity = [];
            foreach ($published as $version) {
                // Under the aggregate locks, record a read-only integrity result. Failure is
                // expected for this exception and never changes or replaces the stored hash.
                $integrity[$version->id] = $this->integrityMatches($version);
            }
            if (!in_array(false, $integrity, true)) {
                throw new OverlayException('Exceptional archive refused: all published versions verify normally.', ['Use the standard archive procedure for verifiable versions.']);
            }

            $before = [
                'is_active' => (bool)$overlay->is_active,
                'current_version_id' => $overlay->current_version_id,
            ];
            if ($overlay->is_active) {
                $overlay->is_active = false;
                $overlay->save();
            }
            $this->audit('exception_deactivated', $overlay, null, null, null, null, [
                'code' => $code,
                'reason' => trim($reason),
                'actor' => trim($actor),
                'before' => $before,
                'after' => ['is_active' => false, 'current_version_id' => $overlay->current_version_id],
                'assignment_dependency_count' => 0,
                'preserved_version_ids' => $versions->pluck('id')->all(),
            ]);

            $archived = [];
            foreach ($published as $version) {
                $storedHash = $version->content_hash;
                $storedScheme = $version->hash_scheme;
                $wasValid = $integrity[$version->id];
                $version->fill([
                    'status' => IsoOverlayVersion::ARCHIVED,
                    'archived_at' => now(),
                    'archived_by' => null,
                ])->save();

                $this->audit('exception_archived', $overlay, $version, null,
                    $storedHash, $storedHash, [
                        'code' => $code,
                        'reason' => trim($reason),
                        'actor' => trim($actor),
                        'integrity_at_archive' => $wasValid,
                        'hash_scheme' => $storedScheme,
                        'stored_hash_preserved' => true,
                        'item_count' => $itemsByVersion[$version->id]->count(),
                        'items_preserved' => true,
                    ]);
                $archived[] = [
                    'version_id' => $version->id,
                    'version_no' => $version->version_no,
                    'hash_scheme' => $storedScheme,
                    'integrity' => $wasValid,
                    'content_hash' => $storedHash,
                ];
            }

            return [
                'overlay_id' => $overlay->id,
                'code' => $code,
                'is_active' => false,
                'current_version_id' => $overlay->current_version_id,
                'archived_versions' => $archived,
                'previously_archived_versions_preserved' => $previouslyArchivedIds,
            ];
        });
    }

    // ---------------------------------------------------------------- assignments

    public function assign(IsoOverlay $overlay, string $targetType, string $targetRef, ?int $userId = null): IsoOverlayAssignment
    {
        $errors = [];
        $targetRef = trim($targetRef);

        if (!in_array($targetType, config('iso_overlay.assignment_targets', []), true)) {
            $errors[] = "Assignment target type {$targetType} is not supported.";
        }
        if ($targetRef === '' || strlen($targetRef) > 64) {
            $errors[] = 'Assignment target reference is required (up to 64 characters).';
        }
        $table = ['department' => 'departments', 'process' => 'processes'][$targetType] ?? null;
        if (!$errors && $table && !$this->flinkisoRecordExists($table, $targetRef)) {
            $errors[] = "The selected FlinkISO {$targetType} does not exist.";
        }
        if ($errors) {
            throw new OverlayException('Assignment not saved.', $errors);
        }

        return DB::transaction(function () use ($overlay, $targetType, $targetRef, $userId) {
            $lockedOverlay = IsoOverlay::whereKey($overlay->id)->lockForUpdate()->firstOrFail();
            if (IsoOverlayAssignment::where(['overlay_id' => $lockedOverlay->id, 'target_type' => $targetType, 'target_ref' => $targetRef])->lockForUpdate()->first()) {
                throw new OverlayException('Assignment not saved.', ['This overlay is already assigned to that target.']);
            }
            $assignment = IsoOverlayAssignment::create([
                'overlay_id' => $lockedOverlay->id,
                'target_type' => $targetType,
                'target_ref' => $targetRef,
                'is_active' => true,
                'assigned_by' => $userId,
            ]);
            $this->audit('assigned', $lockedOverlay, null, $userId, null, null, ['target_type' => $targetType, 'target_ref' => $targetRef]);

            return $assignment;
        });
    }

    public function setAssignmentActive(IsoOverlayAssignment $assignment, bool $active, ?int $userId = null): IsoOverlayAssignment
    {
        return DB::transaction(function () use ($assignment, $active, $userId) {
            $overlay = IsoOverlay::whereKey($assignment->overlay_id)->lockForUpdate()->firstOrFail();
            $lockedAssignment = IsoOverlayAssignment::where('overlay_id', $overlay->id)->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $lockedAssignment->fill(['is_active' => $active])->save();
            $this->audit($active ? 'assignment_enabled' : 'assignment_disabled', $overlay, null, $userId, null, null,
                ['target_type' => $lockedAssignment->target_type, 'target_ref' => $lockedAssignment->target_ref]);

            return $lockedAssignment->fresh();
        });
    }

    // ---------------------------------------------------------------- reading

    /**
     * Canonical, ordered content of a version. Schemes 1-3 are verified against
     * their publication-time library history; scheme 4 hashes pinned snapshots.
     */
    public function snapshot(IsoOverlayVersion $version, ?int $scheme = null, bool $currentRead = false): array
    {
        $scheme = $scheme ?? $version->hashScheme();
        return $this->buildSnapshot($version, $scheme, $currentRead);
    }

    private function buildSnapshot(IsoOverlayVersion $version, int $scheme, bool $currentRead = false): array
    {
        $itemsQuery = IsoOverlayItem::where('version_id', $version->id)->orderBy('type')->orderBy('key');
        if ($currentRead) {
            $itemsQuery->lockForUpdate();
        }
        $items = $itemsQuery->get()
            ->map(function (IsoOverlayItem $item) use ($version, $scheme) {
                $isLibraryReference = $item->ref_source === 'library' && $item->ref_table && $item->ref_id;
                $librarySnapshot = null;
                $refContentHash = null;
                if ($isLibraryReference) {
                    if ($scheme >= 4) {
                        $librarySnapshot = $item->library_snapshot;
                    } elseif ($scheme === 3) {
                        $resolved = $this->legacyLibraryStateForItem($item, $version);
                        $librarySnapshot = $resolved['snapshot'] ?? null;
                        $refContentHash = $resolved['hash'] ?? null;
                    }
                }

                $itemSnapshot = [
                    'type' => $item->type,
                    'key' => $item->key,
                    'parent_key' => $item->parent_key,
                    'ref_source' => $item->ref_source,
                    'ref_table' => $item->ref_table,
                    'ref_id' => $item->ref_id,
                    'label' => $item->label,
                    'sort_order' => (int)$item->sort_order,
                    'data' => $item->data,
                ];

                // Scheme 3 introduced this field; schemes 1 and 2 never had it.
                if ($scheme === 3) {
                    $itemSnapshot['ref_content_hash'] = $refContentHash;
                }
                if ($scheme >= 4) {
                    $itemSnapshot['library_snapshot'] = $librarySnapshot;
                }
                return $this->sortKeys($itemSnapshot);
            })->values()->all();

        $snapshot = [
            'overlay_code' => $version->overlay->code,
            'version_no' => (int)$version->version_no,
            'edition' => $version->edition,
            'items' => $items,
        ];

        if ($scheme >= 2) {
            $snapshot = ['details' => $version->hasRecordedDetails() ? IsoOverlayVersion::canonicalMeta($version->meta) : null] + $snapshot;
        }

        return $snapshot;
    }

    public function contentHash(IsoOverlayVersion $version, ?int $scheme = null, bool $currentRead = false): string
    {
        $scheme = $scheme ?? $version->hashScheme();
        return hash('sha256', json_encode($this->buildSnapshot($version, $scheme, $currentRead), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Build an auxiliary pin for a scheme-3 library reference only after its
     * original published hash has been verified. The pin is deliberately kept
     * outside the legacy canonical form so no historical content hash changes.
     */
    public function authenticatedLegacySnapshotPin(IsoOverlayItem $item, IsoOverlayVersion $version): ?array
    {
        if ($version->hashScheme() !== 3 || $version->isDraft() || !$this->verifyIntegrity($version)) {
            return null;
        }

        $resolved = $this->legacyLibraryState($item->ref_table, (string)$item->ref_id, $version);
        if (!$resolved || empty($resolved['hash_state'])) return null;

        return [
            'format' => 'legacy-scheme-3-v1',
            'hash_state' => $resolved['hash_state'],
        ];
    }

    /** Return publication-time library content separately from the hash canonical form. */
    public function historicalLibrarySnapshots(IsoOverlayVersion $version): array
    {
        $scheme = $version->hashScheme();
        $snapshots = [];
        foreach ($version->items()->get() as $item) {
            if ($item->ref_source !== 'library' || !$item->ref_table || !$item->ref_id) continue;

            if ($scheme >= 4) {
                $content = is_array($item->library_snapshot) ? $item->library_snapshot : null;
                $source = $content === null ? 'missing_publication_snapshot' : 'publication_snapshot';
            } elseif ($scheme === 3) {
                $resolved = $this->legacyLibraryStateForItem($item, $version);
                $content = $resolved['snapshot'] ?? null;
                $source = !empty($resolved['pinned']) ? 'authenticated_legacy_snapshot' : ($content === null ? 'unavailable' : 'version_history');
            } else {
                $content = null;
                $source = 'legacy_scheme_has_no_authenticated_library_content';
            }

            $snapshots[] = [
                'type' => $item->type,
                'key' => $item->key,
                'ref_table' => $item->ref_table,
                'ref_id' => $item->ref_id,
                'source' => $source,
                'content' => $content,
            ];
        }
        return $snapshots;
    }

    /**
     * True when a published or archived version still matches the hash taken at publication.
     */
    public function verifyIntegrity(IsoOverlayVersion $version): bool
    {
        return DB::transaction(function () use ($version) {
            [, $lockedVersion] = $this->lockOverlayVersion($version->id);
            $lockedVersion->items()->lockForUpdate()->get();
            return $this->integrityMatches($lockedVersion);
        });
    }

    // ---------------------------------------------------------------- internals

    /** Lock in the shared order: parent overlay, version, then item rows. */
    private function lockOverlayVersion(int $versionId): array
    {
        // The parent key is immutable; this read only discovers which row to lock first.
        $reference = IsoOverlayVersion::query()->select(['id', 'overlay_id'])->findOrFail($versionId);
        $overlay = IsoOverlay::whereKey($reference->overlay_id)->lockForUpdate()->firstOrFail();
        $version = IsoOverlayVersion::whereKey($versionId)
            ->where('overlay_id', $overlay->id)->lockForUpdate()->firstOrFail();

        return [$overlay, $version];
    }

    private function assertDraft(?IsoOverlayVersion $version): void
    {
        if (!$version || !$version->isDraft()) {
            throw new OverlayException('Only a draft version can be changed. Create a new version to make changes.');
        }
    }

    private function assertPublishedOf(IsoOverlay $overlay, IsoOverlayVersion $version): void
    {
        if ((int)$version->overlay_id !== (int)$overlay->id) {
            throw new OverlayException('The version does not belong to this overlay.');
        }
        if ($version->status !== IsoOverlayVersion::PUBLISHED) {
            throw new OverlayException('Only a published version can be made current.');
        }
    }

    /**
     * A published version can only be made current while it still matches the
     * content hash taken when it was published. This refuses activation or
     * rollback of a version whose stored content has been altered since.
     */
    private function assertIntegrity(IsoOverlayVersion $version): void
    {
        if (!$this->integrityMatches($version)) {
            throw new OverlayException('Integrity check failed.', [
                "Version {$version->version_no} of overlay {$version->overlay->code} does not match the content hash recorded at publication. "
                . 'The version may have been altered after publication, so it cannot be made current.',
            ]);
        }
    }

    private function integrityMatches(IsoOverlayVersion $version): bool
    {
        return !$version->isDraft() && (bool)$version->content_hash
            && hash_equals($version->content_hash, $this->contentHash($version, null, true));
    }

    /**
     * The details recorded in a version. A version published before details were
     * recorded has none; its overlay record's current values are used only as the
     * starting point for a new draft, never written back to that version.
     */
    private function detailsOf(IsoOverlayVersion $version): array
    {
        $source = $version->hasRecordedDetails() ? $version->meta : $version->overlay->only(IsoOverlayVersion::DETAIL_FIELDS);

        return IsoOverlayVersion::canonicalMeta($source);
    }

    /**
     * Bring the overlay record's display copy of the details in line with the
     * version it follows. Versions without recorded details leave it unchanged.
     */
    private function syncOverlayDetails(IsoOverlay $overlay): void
    {
        $overlay->refresh();
        $source = $overlay->detailsVersion();

        if ($source && $source->hasRecordedDetails()) {
            $overlay->fill(IsoOverlayVersion::canonicalMeta($source->meta))->save();
        }
    }

    private function frameworkLabelErrors($value): array
    {
        return $value !== null && mb_strlen(trim((string)$value)) > 120 ? ['Framework label must be up to 120 characters.'] : [];
    }

    private function copyItems(IsoOverlayVersion $from, IsoOverlayVersion $to): void
    {
        foreach (IsoOverlayItem::where('version_id', $from->id)->orderBy('id')->get() as $item) {
            IsoOverlayItem::create($item->only(['type', 'key', 'parent_key', 'ref_source', 'ref_table', 'ref_id', 'label', 'sort_order', 'data'])
                + ['version_id' => $to->id]);
        }
    }

    private function normaliseItem(array $attrs): array
{
    $type = (string)($attrs['type'] ?? '');
    $def = config("iso_overlay.item_types.{$type}");
    $source = $def['ref']['source'] ?? null;
    $refId = isset($attrs['ref_id']) && $attrs['ref_id'] !== '' ? trim((string)$attrs['ref_id']) : null;

    // M9: 'library' source ko bhi ref_table ke saath store karo
    $refSource = match ($source) {
        'flinkiso' => 'flinkiso',
        'library'  => 'library',
        default    => $refId !== null ? 'external' : null,
    };

    return [
        'type' => $type,
        'key' => trim((string)($attrs['key'] ?? '')),
        'parent_key' => isset($attrs['parent_key']) && $attrs['parent_key'] !== '' ? trim((string)$attrs['parent_key']) : null,
        'ref_source' => $refSource,
        'ref_table' => in_array($source, ['flinkiso', 'library'], true) ? $def['ref']['table'] : null,
        'ref_id' => $source === 'none' ? null : $refId,
        'label' => is_array($attrs['label'] ?? null) ? $this->cleanLabel($attrs['label']) : [],
        'sort_order' => (int)($attrs['sort_order'] ?? 0),
        'data' => isset($attrs['data']) && is_array($attrs['data']) && $attrs['data'] !== [] ? $attrs['data'] : null,
    ];
    }

    private function itemErrors(array $row): array
    {
        $errors = [];
        $def = config("iso_overlay.item_types.{$row['type']}");
        if (!$def) {
            return ["Item type {$row['type']} is not a configured item type."];
        }

        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/', $row['key'])) {
            $errors[] = 'Key must be 1 to 100 characters: letters, digits, dot, dash or underscore.';
        }

        $errors = array_merge($errors, $this->labelErrors($row['label'], 'Label'));

        // ────────────────────────────────────────────────────────────────
        // 1. FlinkISO Validation (Existing)
        // ────────────────────────────────────────────────────────────────
        if (($def['ref']['source'] ?? null) === 'flinkiso') {
            if ($row['ref_id'] === null) {
                $errors[] = "A FlinkISO {$def['ref']['table']} reference is required.";
            } elseif (!$this->flinkisoRecordExists($def['ref']['table'], $row['ref_id'])) {
                $errors[] = "FlinkISO {$def['ref']['table']} record {$row['ref_id']} does not exist.";
            }
        }

        // ────────────────────────────────────────────────────────────────
        // 2. M9 Library Validation (NEW - Yeh wala hissa add karna hai)
        // ────────────────────────────────────────────────────────────────
        if (($def['ref']['source'] ?? null) === 'library') {
            if ($row['ref_id'] === null || $row['ref_id'] === '' || (int)$row['ref_id'] === 0) {
                $errors[] = "A content library record in {$def['ref']['table']} is required.";
            } elseif (!$this->libraryRecordExists($def['ref']['table'], (string)$row['ref_id'])) {
                $errors[] = "Default content library record {$row['ref_id']} in {$def['ref']['table']} does not exist or is inactive.";
            }
        }

        // ────────────────────────────────────────────────────────────────
        // 3. Data Validation
        // ────────────────────────────────────────────────────────────────
        if (!empty($def['data'])) {
            $validator = \Illuminate\Support\Facades\Validator::make(['data' => $row['data'] ?? []], $this->prefixRules($def['data']));
            foreach ($validator->errors()->all() as $message) {
                $errors[] = $message;
            }
        }

        if (!$errors && $row['type'] === 'kpi') {
            $errors = array_merge($errors, $this->kpiThresholdErrors($row['data']));
        }
        if (!$errors && $row['type'] === 'risk') {
            $errors = array_merge($errors, $this->riskLevelErrors($row['data']));
        }

        return $errors;
    }

    private function kpiThresholdErrors(array $data): array
    {
        $warning = (float)$data['thresholds']['warning'];
        $critical = (float)$data['thresholds']['critical'];
        $target = (float)$data['target'];

        if ($data['direction'] === 'higher_is_better' && !($target >= $warning && $warning >= $critical)) {
            return ['For higher_is_better, target must be at least warning, and warning at least critical.'];
        }
        if ($data['direction'] === 'lower_is_better' && !($target <= $warning && $warning <= $critical)) {
            return ['For lower_is_better, target must be at most warning, and warning at most critical.'];
        }

        return [];
    }

    private function riskLevelErrors(array $data): array
    {
        $p = (int)$data['probability_scale'];
        $i = (int)$data['impact_scale'];
        $maxScore = $data['scoring_rule'] === 'multiply' ? $p * $i : $p + $i;
        $bounds = array_map(fn($level) => (float)$level['max_score'], $data['levels']);

        $sorted = $bounds;
        sort($sorted);
        if ($sorted !== $bounds || count(array_unique($bounds)) !== count($bounds)) {
            return ['Risk levels must be listed in increasing max_score order without duplicates.'];
        }
        if (end($bounds) < $maxScore) {
            return ["The highest risk level must cover the maximum score of {$maxScore}."];
        }

        return [];
    }

    private function prefixRules(array $rules): array
    {
        $prefixed = [];
        foreach ($rules as $field => $rule) {
            $prefixed["data.{$field}"] = $rule;
        }

        return $prefixed;
    }

    private function labelErrors($label, string $what): array
    {
        if (!is_array($label) || !isset($label['en']) || trim((string)$label['en']) === '') {
            return ["{$what} needs an English (en) value."];
        }

        foreach ($label as $locale => $value) {
            if (!in_array($locale, config('iso_overlay.locales', ['en']), true)) {
                return ["{$what} has an unsupported locale: {$locale}."];
            }
            if (!is_string($value) || mb_strlen($value) > 500) {
                return ["{$what} values must be text of up to 500 characters."];
            }
        }

        return [];
    }

    private function cleanLabel($label): array
    {
        $clean = [];
        foreach ((array)$label as $locale => $value) {
            if (is_string($value) && trim($value) !== '') {
                $clean[$locale] = trim($value);
            }
        }
        ksort($clean);

        return $clean;
    }

    private function flinkisoRecordExists(string $table, string $id): bool
    {
        return DB::connection(self::FLINKISO_CONNECTION)->table($table)->where('id', $id)->exists();
    }

    /**
     * Library references point at the M9 default content tables on the host
     * connection. Only the known library tables are allowed, and soft-deleted
     * rows do not count as existing.
     */
    private function libraryRecordExists(string $table, string $id): bool
    {
        $allowed = [
            'iso_content_workflows',
            'iso_content_checklists',
            'iso_content_kpis',
            'iso_content_risks',
            'iso_content_forms',
        ];

        if (!in_array($table, $allowed, true) || !ctype_digit($id)) {
            return false;
        }

        return DB::table($table)
            ->where('id', $id)
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->exists();
    }

    /** Freeze referenced content on each draft item when it is published. */
    private function pinLibrarySnapshots(IsoOverlayVersion $version): void
    {
        foreach ($version->items()->where('ref_source', 'library')->get() as $item) {
            $snapshot = $this->currentLibrarySnapshot((string)$item->ref_table, (string)$item->ref_id);
            if ($snapshot === null) {
                throw new OverlayException('Version not published.', [
                    "Library reference {$item->ref_table}:{$item->ref_id} cannot be snapshotted. Select an active, non-deleted library record and try again.",
                ]);
            }
            $item->library_snapshot = $snapshot;
            $item->save();
        }
    }

    /** Return a stable business snapshot; deleted/inactive records remain readable here. */
    private function currentLibrarySnapshot(string $table, string $id): ?array
    {
        $class = $this->libraryModel($table);
        if (!$class || !ctype_digit($id)) return null;
        // Use an explicit current locking read rather than Eloquent's normal
        // consistent-read path. The publish transaction may already have a
        // repeatable-read snapshot from version/item validation.
        $raw = DB::table($table)->where('id', $id)->lockForUpdate()->first();
        if (!$raw) return null;
        $record = new $class();
        $record->setRawAttributes((array)$raw, true);
        if (!$record || $record->trashed() || !$record->is_active) return null;

        $snapshot = $record->toArray();
        unset($snapshot['created_at'], $snapshot['updated_at'], $snapshot['deleted_at'], $snapshot['version_history']);
        return $this->sortKeys($snapshot);
    }

    /** Resolve a scheme-3 ref from its authenticated pin, or legacy history until pinned. */
    private function legacyLibraryStateForItem(IsoOverlayItem $item, IsoOverlayVersion $version): ?array
    {
        $pin = $item->library_snapshot;
        if (is_array($pin) && ($pin['format'] ?? null) === 'legacy-scheme-3-v1'
            && is_array($pin['hash_state'] ?? null)) {
            $hashState = $pin['hash_state'];
            ksort($hashState);
            $hash = hash('sha256', json_encode($hashState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $class = $this->libraryModel((string)$item->ref_table);
            if (!$class) return null;
            $record = new $class();
            $record->forceFill($hashState);
            $snapshot = $record->toArray();
            unset($snapshot['created_at'], $snapshot['updated_at'], $snapshot['deleted_at'], $snapshot['version_history']);
            return ['snapshot' => $this->sortKeys($snapshot), 'hash' => $hash, 'hash_state' => $hashState, 'pinned' => true];
        }

        return $this->legacyLibraryState((string)$item->ref_table, (string)$item->ref_id, $version);
    }

    /**
     * Rebuild the library state a legacy scheme 1-3 version referenced. M9
     * version_history stores the pre-update data, so the first entry after
     * publication is the state at publication, even if the live row has changed.
     */
    private function legacyLibraryState(string $table, string $id, IsoOverlayVersion $version): ?array
    {
        $class = $this->libraryModel($table);
        if (!$class || !ctype_digit($id)) return null;
        $record = $class::withTrashed()->find($id);
        if (!$record) return null;

        $history = is_array($record->version_history) ? $record->version_history : [];
        $beforePublication = [];
        foreach ($history as $entry) {
            $savedAt = $entry['saved_at'] ?? null;
            if ($version->published_at && $savedAt
                && \Illuminate\Support\Carbon::parse($savedAt)->greaterThan($version->published_at)) {
                if (is_array($entry['data'] ?? null)) {
                    $record->forceFill($entry['data']);
                }
                break;
            }
            $beforePublication[] = $entry;
        }
        // At first history capture M9 rows commonly had NULL here; retain NULL
        // rather than manufacturing an empty JSON array into the legacy hash.
        $record->forceFill(['version_history' => $beforePublication ?: null]);

        $attributes = $record->getAttributes();
        if (array_key_exists('is_active', $attributes)) {
            // Match the database's 0/1 representation used by the legacy hash.
            $attributes['is_active'] = (int)$record->is_active;
        }
        foreach ($record->getCasts() as $column => $cast) {
            if (!in_array($cast, ['array', 'json', 'object', 'collection'], true) || !isset($attributes[$column])) continue;
            $decoded = json_decode((string)$attributes[$column], true);
            if (json_last_error() === JSON_ERROR_NONE) {
                // The legacy hash read JSON columns directly from MySQL, whose
                // textual representation includes spaces after separators.
                $attributes[$column] = $this->legacyJsonText($decoded);
            }
        }
        unset($attributes['created_at'], $attributes['updated_at'], $attributes['deleted_at']);
        ksort($attributes);
        $hash = hash('sha256', json_encode($attributes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $snapshot = $record->toArray();
        unset($snapshot['created_at'], $snapshot['updated_at'], $snapshot['deleted_at'], $snapshot['version_history']);
        return ['snapshot' => $this->sortKeys($snapshot), 'hash' => $hash, 'hash_state' => $attributes, 'pinned' => false];
    }

    private function legacyJsonText($value): string
    {
        if (!is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (array_is_list($value)) {
            return '[' . implode(', ', array_map(fn ($child) => $this->legacyJsonText($child), $value)) . ']';
        }
        $pairs = [];
        foreach ($value as $key => $child) {
            $pairs[] = json_encode((string)$key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                . ': ' . $this->legacyJsonText($child);
        }
        return '{' . implode(', ', $pairs) . '}';
    }

    private function libraryModel(string $table): ?string
    {
        return [
            'iso_content_workflows' => IsoContentWorkflow::class,
            'iso_content_checklists' => IsoContentChecklist::class,
            'iso_content_kpis' => IsoContentKpi::class,
            'iso_content_risks' => IsoContentRisk::class,
            'iso_content_forms' => IsoContentForm::class,
        ][$table] ?? null;
    }


    private function sortKeys($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_keys($value) !== range(0, count($value) - 1)) {
            ksort($value);
        }

        return array_map(fn($v) => $this->sortKeys($v), $value);
    }

    private function audit(string $action, ?IsoOverlay $overlay, ?IsoOverlayVersion $version, ?int $userId,
                           ?string $beforeHash = null, ?string $afterHash = null, array $payload = []): void
    {
        IsoOverlayAuditLog::create([
            'overlay_id' => $overlay->id ?? null,
            'version_id' => $version->id ?? null,
            'action' => $action,
            'user_id' => $userId,
            'before_hash' => $beforeHash,
            'after_hash' => $afterHash,
            'payload' => $payload ?: null,
        ]);
    }
}
