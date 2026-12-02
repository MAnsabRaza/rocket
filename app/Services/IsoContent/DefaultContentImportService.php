<?php

namespace App\Services\IsoContent;

use App\Models\IsoContentChecklist;
use App\Models\IsoContentForm;
use App\Models\IsoContentKpi;
use App\Models\IsoContentRisk;
use App\Models\IsoContentWorkflow;
use App\Models\IsoOverlay;
use App\Models\IsoOverlayItem;
use App\Models\IsoOverlayVersion;
use App\Services\IsoOverlay\OverlayService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DefaultContentImportService
{
    public function __construct(
        private readonly OverlayService $overlayService,
    ) {}

    /**
     * Master import method. Runs all modules in a single transaction.
     */
    public function importAll(?int $userId = null, bool $dryRun = false, bool $replaceCustomized = false): ImportReport
    {
        $report = new ImportReport();
        $report->dryRun = $dryRun;
        if (!$dryRun) {
            $report->batchId = (string) \Illuminate\Support\Str::uuid();
        }

        $runner = function () use ($userId, $report, $dryRun, $replaceCustomized) {
            if (!$dryRun) $this->lockDefaultOverlayAggregateForImport();
            $report->workflows  = $this->importWorkflows($userId, $dryRun, $replaceCustomized, $report->batchId);
            $report->checklists = $this->importChecklists($userId, $dryRun, $replaceCustomized, $report->batchId);
            $report->kpis       = $this->importKpis($userId, $dryRun, $replaceCustomized, $report->batchId);
            $report->risks      = $this->importRisks($userId, $dryRun, $replaceCustomized, $report->batchId);
            $report->forms      = $this->importForms($userId, $dryRun, $replaceCustomized, $report->batchId);
            $report->overlay = $this->ensureDefaultOverlay($userId, $dryRun, $report);
        };

        if ($dryRun) {
            $runner();
        } else {
            DB::transaction($runner);
        }

        Log::info('Default ISO content imported', $report->toArray());
        return $report;
    }

    /**
     * Match overlay publication/reference writes: lock overlay, draft version,
     * then items before the import starts locking library rows. This prevents
     * an import/publish deadlock while preserving one aggregate lock order.
     */
    private function lockDefaultOverlayAggregateForImport(): void
    {
        $overlay = IsoOverlay::where('code', 'default_iso_pack')->lockForUpdate()->first();
        if (!$overlay) return;

        $draft = IsoOverlayVersion::where('overlay_id', $overlay->id)
            ->where('status', IsoOverlayVersion::DRAFT)
            ->orderByDesc('version_no')->lockForUpdate()->first();
        if ($draft) $draft->items()->orderBy('id')->lockForUpdate()->get();
    }

    // ────────────────────────────────────────────────────────────────
    // Module Importers (idempotent; customized rows are preserved by default)
    // ────────────────────────────────────────────────────────────────

    public function importWorkflows(?int $userId = null, bool $dryRun = false, bool $replaceCustomized = false, ?string $batchId = null): ModuleReport
    {
        $rows = $this->load('workflows');
        $rep  = new ModuleReport('workflows', count($rows), $batchId);

        foreach ($rows as $row) {
            $this->saveWorkflow($row, $userId, $dryRun, $replaceCustomized, $rep);
        }
        return $rep;
    }

    public function importChecklists(?int $userId = null, bool $dryRun = false, bool $replaceCustomized = false, ?string $batchId = null): ModuleReport
    {
        $rows = $this->load('checklists');
        $rep  = new ModuleReport('checklists', count($rows), $batchId);

        foreach ($rows as $row) {
            $this->saveChecklist($row, $userId, $dryRun, $replaceCustomized, $rep);
        }
        return $rep;
    }

    public function importKpis(?int $userId = null, bool $dryRun = false, bool $replaceCustomized = false, ?string $batchId = null): ModuleReport
    {
        $rows = $this->load('kpis');
        $rep  = new ModuleReport('kpis', count($rows), $batchId);

        foreach ($rows as $row) {
            $this->saveKpi($row, $userId, $dryRun, $replaceCustomized, $rep);
        }
        return $rep;
    }

    public function importRisks(?int $userId = null, bool $dryRun = false, bool $replaceCustomized = false, ?string $batchId = null): ModuleReport
    {
        $rows = $this->load('risks');
        $rep  = new ModuleReport('risks', count($rows), $batchId);

        foreach ($rows as $row) {
            $this->saveRisk($row, $userId, $dryRun, $replaceCustomized, $rep);
        }
        return $rep;
    }

    public function importForms(?int $userId = null, bool $dryRun = false, bool $replaceCustomized = false, ?string $batchId = null): ModuleReport
    {
        $rows = $this->load('forms');
        $rep  = new ModuleReport('forms', count($rows), $batchId);

        foreach ($rows as $row) {
            $this->saveForm($row, $userId, $dryRun, $replaceCustomized, $rep);
        }
        return $rep;
    }

    // ────────────────────────────────────────────────────────────────
    // Save Methods (Used by Seeder & Admin Edit Screens)
    // ────────────────────────────────────────────────────────────────

    public function importRow(string $type, array $row, ?int $userId = null, bool $replaceCustomized = false): string
    {
        $model = match ($type) {
            'workflows' => $this->saveWorkflow($row, $userId, false, $replaceCustomized),
            'checklists' => $this->saveChecklist($row, $userId, false, $replaceCustomized),
            'kpis' => $this->saveKpi($row, $userId, false, $replaceCustomized),
            'risks' => $this->saveRisk($row, $userId, false, $replaceCustomized),
            'forms' => $this->saveForm($row, $userId, false, $replaceCustomized),
            default => throw new \InvalidArgumentException("Unsupported ISO content type: {$type}"),
        };

        return $model->technical_key;
    }

    public function saveWorkflow(array $row, ?int $userId = null, bool $dryRun = false, bool $replaceCustomized = false, ?ModuleReport $report = null): ?IsoContentWorkflow
    {
        $this->validateRequired($row, ['technical_key', 'category', 'name', 'states', 'transitions']);
        $this->validateTechnicalKey($row['technical_key']);
        $this->validateLocalizedName($row['name']);
        $this->validateStatesTransitions($row);

        $keys = ['category', 'name', 'description', 'states', 'transitions', 'roles', 'settings', 'is_active'];
        return $this->syncRecord(IsoContentWorkflow::class, $row, $keys, $userId, $dryRun, $replaceCustomized, $report);
    }

    public function saveChecklist(array $row, ?int $userId = null, bool $dryRun = false, bool $replaceCustomized = false, ?ModuleReport $report = null): ?IsoContentChecklist
    {
        $this->validateRequired($row, ['technical_key', 'name', 'schema']);
        $this->validateTechnicalKey($row['technical_key']);
        $this->validateLocalizedName($row['name']);
        $this->validateChecklistSchema($row['schema']);

        $keys = ['standard_ref', 'name', 'description', 'schema', 'scoring', 'is_active'];
        return $this->syncRecord(IsoContentChecklist::class, $row, $keys, $userId, $dryRun, $replaceCustomized, $report);
    }

    public function saveKpi(array $row, ?int $userId = null, bool $dryRun = false, bool $replaceCustomized = false, ?ModuleReport $report = null): ?IsoContentKpi
    {
        $this->validateRequired($row, ['technical_key', 'category', 'name', 'formula', 'unit', 'thresholds']);
        $this->validateTechnicalKey($row['technical_key']);
        $this->validateLocalizedName($row['name']);
        $this->validateFormula($row['formula']);
        $this->validateThresholds($row['thresholds']);

        $keys = ['category', 'name', 'description', 'clause_ref', 'formula', 'unit', 'frequency', 'calculation', 'thresholds', 'roles', 'source', 'is_active'];
        return $this->syncRecord(IsoContentKpi::class, $row, $keys, $userId, $dryRun, $replaceCustomized, $report);
    }

    public function saveRisk(array $row, ?int $userId = null, bool $dryRun = false, bool $replaceCustomized = false, ?ModuleReport $report = null): ?IsoContentRisk
    {
        $this->validateRequired($row, ['technical_key', 'category', 'name']);
        $this->validateTechnicalKey($row['technical_key']);
        $this->validateLocalizedName($row['name']);
        $this->validateRiskScales($row);

        $keys = ['category', 'name', 'description', 'causes', 'consequences', 'default_probability', 'default_impact', 'probability_scale', 'impact_scale', 'scoring_rule', 'levels', 'residual', 'mitigations', 'controls', 'is_active'];
        return $this->syncRecord(IsoContentRisk::class, $row, $keys, $userId, $dryRun, $replaceCustomized, $report);
    }

    public function saveForm(array $row, ?int $userId = null, bool $dryRun = false, bool $replaceCustomized = false, ?ModuleReport $report = null): ?IsoContentForm
    {
        $this->validateRequired($row, ['technical_key', 'category', 'name', 'schema']);
        $this->validateTechnicalKey($row['technical_key']);
        $this->validateLocalizedName($row['name']);
        $this->validateFormSchema($row['schema']);

        $keys = ['category', 'name', 'description', 'schema', 'approval', 'is_active'];
        return $this->syncRecord(IsoContentForm::class, $row, $keys, $userId, $dryRun, $replaceCustomized, $report);
    }

    /**
     * Shared, version-aware sync logic for all five library tables.
     *
     * - New rows are created.
     * - Identical rows are skipped (no write).
     * - Changed rows are preserved by default and reported as conflicts.
     * - Replacement is opt-in; before replacement the current active row is
     *   snapshotted into version_history and the report records changed fields.
     * - In dry-run mode nothing is written; conflicts are still reported.
     */
    private function syncRecord(string $class, array $row, array $keys, ?int $userId, bool $dryRun, bool $replaceCustomized, ?ModuleReport $report): ?\Illuminate\Database\Eloquent\Model
    {
        if ($dryRun) {
            return $this->syncRecordLocked($class, $row, $keys, $userId, true, $replaceCustomized, $report);
        }

        // Hold the target row lock from the current-state read through mutation
        // and batch snapshot creation. If a user edit wins first, import sees
        // and preserves/reports it; if import wins, the user edit waits and is
        // applied after this transaction commits.
        return DB::transaction(fn () => $this->syncRecordLocked(
            $class, $row, $keys, $userId, false, $replaceCustomized, $report
        ));
    }

    private function syncRecordLocked(string $class, array $row, array $keys, ?int $userId, bool $dryRun, bool $replaceCustomized, ?ModuleReport $report): ?\Illuminate\Database\Eloquent\Model
    {
        $technicalKey = $row['technical_key'];
        $existingQuery = $class::where('technical_key', $technicalKey);
        if (!$dryRun) $existingQuery->lockForUpdate();
        $existing = $existingQuery->first();

        $content = Arr::only($row, $keys);
        $incoming = $content + ['updated_by' => $userId];

        if (!$existing) {
            if ($dryRun) {
                if ($report) { $report->created++; $report->createdKeys[] = $technicalKey; }
                return null;
            }
            $record = $class::create(array_merge(['technical_key' => $technicalKey, 'version' => (int) ($row['version'] ?? 1)], $incoming));
            if ($report) {
                $report->created++;
                $report->createdKeys[] = $technicalKey;
                if ($report->batchId) {
                    $after = $record->fresh()->getAttributes();
                    $report->mutations[] = ['operation' => 'created', 'technical_key' => $technicalKey, 'id' => $record->getKey(), 'after' => $after, 'after_hash' => $this->stateHash($after)];
                }
            }
            return $record;
        }

        // Compare only imported business content. updated_by is audit metadata,
        // not a customization conflict and must not cause a false replacement.
        $current = Arr::only($existing->toArray(), $keys);
        $changedFields = $this->changedFields($current, $content);
        $differs = $changedFields !== [];

        if (!$differs) {
            if ($report) { $report->skipped++; }
            return $existing;
        }

        if ($report) {
            $report->conflicts[] = $technicalKey;
            $report->conflictDetails[] = [
                'technical_key' => $technicalKey,
                'changed_fields' => $changedFields,
                'action' => $dryRun ? ($replaceCustomized ? 'would_replace' : 'would_preserve') : ($replaceCustomized ? 'replaced' : 'preserved'),
            ];
        }

        if ($dryRun) {
            return $existing;
        }

        if (!$replaceCustomized) {
            if ($report) {
                $report->skipped++;
                $report->preservedKeys[] = $technicalKey;
            }
            return $existing;
        }

        // Keep an exact, batch-tagged database snapshot for guarded rollback.
        $before = $existing->getAttributes();
        $history = $existing->version_history ?? [];
        $history[] = [
            'version'  => $existing->version,
            'saved_at' => now()->toIso8601String(),
            'saved_by' => $userId,
            'import_batch_id' => $report?->batchId,
            'data'     => Arr::except($existing->toArray(), ['version_history', 'created_at', 'updated_at', 'deleted_at']),
        ];
        $existing->forceFill(['version_history' => $history])->saveQuietly();

        $existing->increment('version');
        $existing->refresh();

        $existing->fill($incoming)->save();
        if ($report) {
            $report->updated++;
            $report->replacedKeys[] = $technicalKey;
        }

        $updated = $existing->fresh();
        if ($report?->batchId) {
            $after = $updated->getAttributes();
            $report->mutations[] = ['operation' => 'updated', 'technical_key' => $technicalKey, 'id' => $updated->getKey(), 'before' => $before, 'after' => $after, 'after_hash' => $this->stateHash($after)];
        }
        return $updated;
    }

    /**
     * Roll back a previous real import using its report.
     *
     * - Rows that were created are soft-deleted.
     * - Rows that were updated are restored from their last version_history snapshot
     *   and their version is decremented.
     */
    public function rollbackImport(ImportReport $report, ?int $userId = null): array
    {
        if ($report->dryRun || !$report->batchId) {
            throw new \InvalidArgumentException('Only a real import with a batch identifier can be rolled back.');
        }
        $pairs = [
            'workflows'  => IsoContentWorkflow::class,
            'checklists' => IsoContentChecklist::class,
            'kpis'       => IsoContentKpi::class,
            'risks'      => IsoContentRisk::class,
            'forms'      => IsoContentForm::class,
        ];

        $conflicts = DB::transaction(function () use ($report, $pairs, $userId) {
            $conflicts = $this->rollbackOverlay($report);
            foreach ($pairs as $prop => $class) {
                $mr = $report->{$prop};
                if (!$mr instanceof ModuleReport) continue;
                if ($mr->batchId !== $report->batchId) {
                    $conflicts[] = ['module' => $prop, 'reason' => 'module_batch_mismatch'];
                    continue;
                }

                foreach (array_reverse($mr->mutations) as $mutation) {
                    // Serialize rollback against edits/deletes to this exact row.
                    // A later writer either finishes before this read (and fails
                    // the batch hash check) or waits until compensation commits.
                    $row = $class::withTrashed()->whereKey($mutation['id'] ?? null)->lockForUpdate()->first();
                    if (!$row) {
                        $conflicts[] = ['module' => $prop, 'technical_key' => $mutation['technical_key'] ?? null, 'reason' => 'record_missing'];
                        continue;
                    }
                    $current = $row->getAttributes();
                    if (!hash_equals((string) ($mutation['after_hash'] ?? ''), $this->stateHash($current))) {
                        $conflicts[] = ['module' => $prop, 'technical_key' => $mutation['technical_key'] ?? null, 'reason' => 'record_changed_after_import'];
                        continue;
                    }

                    if (($mutation['operation'] ?? null) === 'updated') {
                        $before = $mutation['before'] ?? null;
                        if (!is_array($before)) {
                            $conflicts[] = ['module' => $prop, 'technical_key' => $mutation['technical_key'] ?? null, 'reason' => 'batch_snapshot_missing'];
                            continue;
                        }
                        DB::table($row->getTable())->where('id', $row->getKey())->update(Arr::except($before, ['id']));
                        $restored = $class::withTrashed()->whereKey($row->getKey())->lockForUpdate()->first();
                        if (!$restored || !hash_equals($this->stateHash($before), $this->stateHash($restored->getAttributes()))) {
                            throw new \RuntimeException("Rollback restore could not be verified for {$prop}:{$mutation['technical_key']}.");
                        }
                    } elseif (($mutation['operation'] ?? null) === 'created') {
                        // Reference creation takes the same library-row lock in
                        // IsoOverlayItem's saving hook. This makes this check
                        // and the following soft-delete atomic against a new link.
                        $referenced = IsoOverlayItem::query()->where('ref_table', $row->getTable())
                            ->where('ref_id', (string) $row->getKey())->exists();
                        if ($referenced) {
                            $conflicts[] = ['module' => $prop, 'technical_key' => $mutation['technical_key'] ?? null, 'reason' => 'record_referenced_by_overlay'];
                            continue;
                        }
                        if (method_exists($row, 'trashed') && $row->trashed()) continue;
                        if (!$row->delete()) {
                            throw new \RuntimeException("Rollback soft-delete failed for {$prop}:{$mutation['technical_key']}.");
                        }
                        $deleted = $class::withTrashed()->whereKey($row->getKey())->first();
                        if (!$deleted || !method_exists($deleted, 'trashed') || !$deleted->trashed()) {
                            throw new \RuntimeException("Rollback soft-delete could not be verified for {$prop}:{$mutation['technical_key']}.");
                        }
                    }
                }
            }
            return $conflicts;
        });

        Log::info('Default ISO content import rolled back', ['batch_id' => $report->batchId, 'conflicts' => $conflicts]);
        return $conflicts;
    }

    private function stateHash(array $state): string
    {
        return hash('sha256', $this->canonicalJson($state));
    }

    private function changedFields(array $current, array $incoming): array
    {
        $changed = [];
        foreach ($incoming as $key => $value) {
            $old = array_key_exists($key, $current) ? $current[$key] : null;
            if ($this->canonicalJson($old) !== $this->canonicalJson($value)) {
                $changed[] = $key;
            }
        }
        return $changed;
    }

    private function canonicalJson($value): string
    {
        if (is_array($value)) {
            $isList = array_is_list($value);
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->canonicalJson($v);
            }
            if (!$isList) {
                ksort($out);
            }
            return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (is_bool($value) || $value === null) {
            return json_encode($value);
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    // ────────────────────────────────────────────────────────────────
    // Overlay Integration
    // ────────────────────────────────────────────────────────────────

    public function ensureDefaultOverlay(?int $userId = null, bool $dryRun = false, ?ImportReport $report = null): ?string
    {
        $code = 'default_iso_pack';
        $overlay = IsoOverlay::where('code', $code)->first();
        $overlayCreated = false;
        $draft = $overlay?->draftVersion();
        $draftWasMissing = !$draft;
        $initializeOverlay = !$overlay || !$overlay->versions()->exists();
        $desired = $this->defaultOverlayItems();

        if ($dryRun) {
            $existing = $draft ? $draft->items()->get() : collect();
            if ($report) {
                $report->overlaySync = $this->planOverlaySync($desired, $existing, $initializeOverlay);
                $this->appendOverlayMetadataConflict($report->overlaySync, $draft ?? $overlay?->detailsVersion());
                $report->overlaySync['would_create_overlay'] = !$overlay;
                $report->overlaySync['would_create_draft'] = (bool) $overlay && !$draft;
            }
            return $overlay?->code ?? $code;
        }

        if (!$overlay) {
            $overlayCreated = true;
            $overlay = $this->overlayService->createOverlay([
                'code'            => $code,
                'name'            => ['en' => 'Default ISO Pack', 'ar' => 'الحزمة الافتراضية'],
                'description'     => ['en' => 'Shipped default workflows, checklists, KPIs, risks and forms.'],
                'framework_label' => 'Multi-standard',
            ], $userId);
            $draft = $overlay->draftVersion();
        }

        if (!$draft) {
            $published = $overlay->versions()->where('status', '!=', IsoOverlayVersion::DRAFT)
                ->orderByDesc('version_no')->first();
            $draft = $published
                ? $this->overlayService->newVersion($overlay, $published, $userId)
                : $this->overlayService->newVersion($overlay, null, $userId);
        }

        $existing = $draft->items()->get();
        $sync = $this->planOverlaySync($desired, $existing, $initializeOverlay);
        $this->appendOverlayMetadataConflict($sync, $draft);
        $maxOrder = (int) ($existing->max('sort_order') ?? 0);
        $byIdentity = $existing->keyBy(fn (IsoOverlayItem $item) => $item->type . '|' . $item->key);

        foreach ($desired as $item) {
            $identity = $item['type'] . '|' . $item['key'];
            $current = $byIdentity->get($identity);

            if ($current) {
                // Existing overlay items are immutable from the re-import path:
                // preserve their source link, label, selection, order, and data.
                continue;
            }

            // Existing versions encode a customer's item selection. A missing
            // default may have been intentionally excluded, so only seed the
            // initial version. Later imports report omissions instead of
            // silently selecting those items again.
            if (!$initializeOverlay) continue;

            $maxOrder++;
            $extraData = isset($item['data']) && is_array($item['data']) ? $item['data'] : [];
            $this->linkLibraryItem($draft, $item['type'], $item['model'], $maxOrder, $extraData);
            $sync['added']++;
        }

        $sync['would_add'] = 0;
        if ($report) {
            $report->overlaySync = $sync;
            if ($report->batchId && $draftWasMissing) {
                $currentItems = $draft->items()->get();
                $itemsState = $currentItems->map(fn (IsoOverlayItem $item) => $item->getAttributes())->all();
                $report->overlayRollbackState = [
                    'overlay_id' => $overlay->id,
                    'overlay_created' => $overlayCreated,
                    'overlay_after_hash' => $this->stateHash($overlay->fresh()->getAttributes()),
                    'version_id' => $draft->id,
                    'version_after_hash' => $this->stateHash($draft->fresh()->getAttributes()),
                    'version_items_after_hash' => $this->stateHash($itemsState),
                    // A freshly-created draft may copy items from a published
                    // version. Those copies are also batch-created rows.
                    'created_items' => $currentItems->map(fn (IsoOverlayItem $item) => [
                        'id' => $item->id,
                        'after_hash' => $this->stateHash($item->getAttributes()),
                    ])->all(),
                ];
            }
        }
        return $overlay->code;
    }

    /** Build the current active library references in deterministic order. */
    private function defaultOverlayItems(): array
    {
        $items = [];
        foreach ([
            ['workflow', IsoContentWorkflow::class],
            ['checklist', IsoContentChecklist::class],
            ['form', IsoContentForm::class],
            ['kpi', IsoContentKpi::class],
            ['risk', IsoContentRisk::class],
        ] as [$type, $class]) {
            foreach ($class::active()->get() as $model) {
                $data = [];
                if ($type === 'kpi') {
                    $data = [
                        'formula' => $model->formula,
                        'unit' => $model->unit,
                        'frequency' => $model->frequency,
                        'calculation' => $model->calculation,
                        'target' => (float) ($model->thresholds['target'] ?? 0),
                        'thresholds' => [
                            'warning' => (float) ($model->thresholds['warning'] ?? 0),
                            'critical' => (float) ($model->thresholds['critical'] ?? 0),
                        ],
                        'direction' => $model->thresholds['direction'] ?? 'higher_is_better',
                        'roles' => $model->roles,
                        'source' => $this->toText($model->source),
                    ];
                } elseif ($type === 'risk') {
                    $levels = [];
                    foreach (is_array($model->levels) ? $model->levels : [] as $level) {
                        if (!is_array($level) || !isset($level['max_score'], $level['label'])) continue;
                        $label = $level['label'];
                        if (is_array($label)) {
                            $label = $label[app()->getLocale()]
                                ?? $label[config('app.fallback_locale', 'en')]
                                ?? reset($label)
                                ?: '';
                        }
                        $levels[] = ['max_score' => (float) $level['max_score'], 'label' => is_scalar($label) ? (string) $label : ''];
                    }
                    if (!$levels) {
                        $levels = [
                            ['max_score' => 4.0, 'label' => 'Low'],
                            ['max_score' => 9.0, 'label' => 'Medium'],
                            ['max_score' => 16.0, 'label' => 'High'],
                            ['max_score' => 25.0, 'label' => 'Critical'],
                        ];
                    }
                    $data = [
                        'category' => (string) ($model->category ?? 'operational'),
                        'probability_scale' => (int) ($model->probability_scale ?? 5),
                        'impact_scale' => (int) ($model->impact_scale ?? 5),
                        'scoring_rule' => (string) ($model->scoring_rule ?? 'multiply'),
                        'levels' => $levels,
                        'mitigation' => $this->toText($model->mitigations),
                        'controls' => $model->controls,
                    ];
                }
                $items[] = [
                    'type' => $type,
                    'key' => $model->technical_key,
                    'ref_table' => $model->getTable(),
                    'ref_id' => (string) $model->id,
                    'label' => $model->name,
                    'data' => $data ?: null,
                    'model' => $model,
                ];
            }
        }
        return $items;
    }

    /** Describe missing defaults and collisions without changing the overlay. */
    private function planOverlaySync(array $desired, $existing, bool $initializeOverlay): array
    {
        $byIdentity = $existing->keyBy(fn (IsoOverlayItem $item) => $item->type . '|' . $item->key);
        $missing = [];
        $conflicts = [];
        foreach ($desired as $item) {
            $current = $byIdentity->get($item['type'] . '|' . $item['key']);
            if (!$current) {
                $key = $item['type'] . ':' . $item['key'];
                $missing[] = $key;
                if (!$initializeOverlay) {
                    $conflicts[] = [
                        'key' => $key,
                        'item_id' => null,
                        'changed_fields' => ['selection'],
                        'action' => 'preserved_selection_not_linked',
                    ];
                }
                continue;
            }

            $changed = [];
            if ($current->ref_source !== 'library') $changed[] = 'ref_source';
            if ($this->canonicalJson($current->label) !== $this->canonicalJson($item['label'])) $changed[] = 'label';
            if ($this->canonicalJson($current->data) !== $this->canonicalJson($item['data'])) $changed[] = 'data';
            if ($current->ref_source === 'library') {
                if ($current->ref_table !== $item['ref_table'] || (string) $current->ref_id !== (string) $item['ref_id']) $changed[] = 'library_reference';
            }
            if ($changed) {
                $conflicts[] = [
                    'key' => $item['type'] . ':' . $item['key'],
                    'item_id' => $current->id,
                    'changed_fields' => array_values(array_unique($changed)),
                    'action' => $current->ref_source === 'library' ? 'preserved' : 'preserved_overlay_item_collision',
                ];
            }
        }

        // Compare relative order only among links that actually exist. This
        // avoids treating intentionally omitted/new defaults as order changes.
        $desiredIdentities = array_map(fn ($item) => $item['type'] . '|' . $item['key'], $desired);
        $desiredSet = array_fill_keys($desiredIdentities, true);
        $actualOrder = $existing
            ->filter(fn (IsoOverlayItem $item) => isset($desiredSet[$item->type . '|' . $item->key]))
            ->sortBy(fn (IsoOverlayItem $item) => sprintf('%010d:%010d', $item->sort_order, $item->id))
            ->map(fn (IsoOverlayItem $item) => $item->type . '|' . $item->key)
            ->values()->all();
        $expectedOrder = array_values(array_filter($desiredIdentities, fn ($identity) => $byIdentity->has($identity)));
        if ($actualOrder !== $expectedOrder) {
            $conflicts[] = [
                'key' => 'overlay_order',
                'item_id' => null,
                'changed_fields' => ['sort_order'],
                'action' => 'preserved_custom_order',
            ];
        }

        return [
            'added' => 0,
            'would_add' => $initializeOverlay ? count($missing) : 0,
            'not_linked' => $initializeOverlay ? [] : $missing,
            'relinked' => 0,
            'missing_keys' => $missing,
            'conflicts' => $conflicts,
        ];
    }

    private function appendOverlayMetadataConflict(array &$sync, ?IsoOverlayVersion $version): void
    {
        if (!$version) return;

        $defaults = IsoOverlayVersion::canonicalMeta([
            'name' => ['en' => 'Default ISO Pack', 'ar' => 'الحزمة الافتراضية'],
            'description' => ['en' => 'Shipped default workflows, checklists, KPIs, risks and forms.'],
            'framework_label' => 'Multi-standard',
            'flinkiso_standard_id' => null,
        ]);
        $current = IsoOverlayVersion::canonicalMeta($version->meta);
        $changed = [];
        foreach ($defaults as $field => $value) {
            if ($this->canonicalJson($current[$field] ?? null) !== $this->canonicalJson($value)) {
                $changed[] = $field;
            }
        }
        if ($changed) {
            $sync['conflicts'][] = [
                'key' => 'overlay:default_iso_pack',
                'item_id' => null,
                'changed_fields' => $changed,
                'action' => 'preserved_overlay_metadata',
            ];
        }
    }

    /**
     * Link a library record to the overlay version with optional extra data.
     */
    private function linkLibraryItem(IsoOverlayVersion $draft, string $type, $model, int $order, array $extraData = []): IsoOverlayItem
    {
        return IsoOverlayItem::create([
            'version_id' => $draft->id,
            'type'       => $type,
            'key'        => $model->technical_key,
            'ref_source' => 'library',
            'ref_table'  => $model->getTable(),
            'ref_id'     => (string) $model->id,
            'label'      => $model->name,
            'sort_order' => $order,
            'data'       => !empty($extraData) ? $extraData : null,
        ]);
    }

    /** Restore only overlay rows created by this batch and still unchanged. */
    private function rollbackOverlay(ImportReport $report): array
    {
        $state = $report->overlayRollbackState;
        if (!$state) return [];

        $conflicts = [];
        // Match OverlayService's aggregate lock order: overlay, version, items.
        $overlay = IsoOverlay::whereKey($state['overlay_id'] ?? null)->lockForUpdate()->first();
        $version = $overlay
            ? IsoOverlayVersion::where('overlay_id', $overlay->id)->whereKey($state['version_id'] ?? null)->lockForUpdate()->first()
            : null;
        if (!$overlay || !$version) {
            return [['module' => 'overlay', 'reason' => 'overlay_or_version_missing']];
        }

        if (!$version->isDraft()) {
            return [['module' => 'overlay', 'reason' => 'version_no_longer_draft']];
        }

        $lockedItems = $version->items()->lockForUpdate()->get();
        $itemsState = $lockedItems->map(fn (IsoOverlayItem $item) => $item->getAttributes())->all();
        $wholeVersionUnchanged = hash_equals((string) ($state['version_after_hash'] ?? ''), $this->stateHash($version->getAttributes()))
            && hash_equals((string) ($state['version_items_after_hash'] ?? ''), $this->stateHash($itemsState));
        $hasAssignment = $overlay->assignments()->exists();

        // Once a newly-created overlay has been assigned, its items may already
        // be in use. Keep the entire overlay and its library references intact.
        if (($state['overlay_created'] ?? false) && $hasAssignment) {
            return [['module' => 'overlay', 'reason' => 'new_overlay_assigned_after_import']];
        }

        if ($wholeVersionUnchanged) {
            foreach ($lockedItems as $item) {
                if (!$item->delete() || IsoOverlayItem::whereKey($item->id)->exists()) {
                    throw new \RuntimeException("Rollback could not remove imported overlay item {$item->id}.");
                }
            }
            if (!$version->delete() || IsoOverlayVersion::whereKey($version->id)->exists()) {
                throw new \RuntimeException("Rollback could not remove imported overlay draft {$version->id}.");
            }
        } else {
            foreach ($state['created_items'] ?? [] as $created) {
                $item = $lockedItems->firstWhere('id', $created['id'] ?? null);
                if (!$item) continue;
                if ($item->version_id == $version->id && hash_equals((string) ($created['after_hash'] ?? ''), $this->stateHash($item->getAttributes()))) {
                    if (!$item->delete() || IsoOverlayItem::whereKey($item->id)->exists()) {
                        throw new \RuntimeException("Rollback could not remove imported overlay item {$item->id}.");
                    }
                } else {
                    $conflicts[] = ['module' => 'overlay', 'item_id' => $created['id'] ?? null, 'reason' => 'overlay_item_changed_after_import'];
                }
            }
            if ($state['overlay_created'] ?? false) {
                $conflicts[] = ['module' => 'overlay', 'reason' => 'new_overlay_has_later_changes'];
            } elseif (!$wholeVersionUnchanged) {
                $conflicts[] = ['module' => 'overlay', 'reason' => 'overlay_version_changed_after_import'];
            }
        }

        if (($state['overlay_created'] ?? false) && !$hasAssignment && !$overlay->versions()->exists()) {
            if (hash_equals((string) ($state['overlay_after_hash'] ?? ''), $this->stateHash($overlay->fresh()->getAttributes()))) {
                if (!$overlay->delete() || IsoOverlay::whereKey($overlay->id)->exists()) {
                    throw new \RuntimeException("Rollback could not remove the imported ISO overlay {$overlay->id}.");
                }
            } else {
                $conflicts[] = ['module' => 'overlay', 'reason' => 'new_overlay_changed_after_import'];
            }
        }

        return $conflicts;
    }

    private function toText($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value)) {
            return $value;
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null;
    }

    // ────────────────────────────────────────────────────────────────
    // Validation Helpers
    // ────────────────────────────────────────────────────────────────

    private function load(string $module): array
    {
        $path = database_path("seeders/content/{$module}.php");
        if (!is_file($path)) {
            throw new \RuntimeException("Default content file not found: {$path}");
        }
        $data = require $path;
        if (!is_array($data)) {
            throw new \RuntimeException("Default content file must return an array: {$path}");
        }
        return $data;
    }

    private function validateRequired(array $row, array $keys): void
    {
        foreach ($keys as $k) {
            if (!array_key_exists($k, $row) || $row[$k] === null || $row[$k] === '') {
                throw new \InvalidArgumentException("Missing required field '{$k}' in row " . ($row['technical_key'] ?? '?'));
            }
        }
    }

    private function validateTechnicalKey(string $key): void
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$/', $key)) {
            throw new \InvalidArgumentException(
                "Technical key '{$key}' must be 1-80 characters: letters, digits, dot, dash or underscore."
            );
        }
    }

    private function validateLocalizedName($name): void
    {
        if (!is_array($name) || trim((string) ($name['en'] ?? '')) === '') {
            throw new \InvalidArgumentException('Every library row needs an English (en) name.');
        }
    }

    private function validateStatesTransitions(array $row): void
    {
        $stateKeys = array_column($row['states'], 'key');
        if (count($stateKeys) !== count(array_unique($stateKeys))) {
            throw new \InvalidArgumentException("Duplicate state keys in workflow {$row['technical_key']}");
        }
        foreach ($row['transitions'] as $t) {
            if (!in_array($t['from'], $stateKeys, true) || !in_array($t['to'], $stateKeys, true)) {
                throw new \InvalidArgumentException(
                    "Transition references unknown state in workflow {$row['technical_key']}: {$t['from']} -> {$t['to']}"
                );
            }
        }
        $initials = array_filter($row['states'], fn($s) => ($s['kind'] ?? null) === 'initial');
        if (count($initials) !== 1) {
            throw new \InvalidArgumentException("Workflow {$row['technical_key']} must have exactly one initial state");
        }
    }

    private function validateChecklistSchema(array $schema): void
    {
        $seen = [];
        foreach ($schema as $section) {
            foreach ($section['questions'] ?? [] as $q) {
                if (isset($seen[$q['key']])) {
                    throw new \InvalidArgumentException("Duplicate question key: {$q['key']}");
                }
                $seen[$q['key']] = true;
            }
        }
    }

    private function validateFormSchema(array $schema): void
    {
        $seen = [];
        foreach ($schema as $section) {
            foreach ($section['fields'] ?? [] as $f) {
                if (isset($seen[$f['key']])) {
                    throw new \InvalidArgumentException("Duplicate field key: {$f['key']}");
                }
                $seen[$f['key']] = true;
            }
        }
    }

    private function validateFormula(string $formula): void
    {
        $allowed = '/^(?:[a-z_][a-z0-9_]*|\d+(?:\.\d+)?|\s|\+|\-|\*|\/|\(|\)|,)+$/i';
        if (!preg_match($allowed, $formula)) {
            throw new \InvalidArgumentException("Unsafe formula: {$formula}");
        }
        $banned = ['exec', 'eval', 'system', 'shell', 'passthru', 'assert'];
        foreach ($banned as $b) {
            if (stripos($formula, $b) !== false) {
                throw new \InvalidArgumentException("Forbidden token in formula: {$b}");
            }
        }
    }

    private function validateThresholds(array $t): void
    {
        foreach (['target', 'warning', 'critical', 'direction'] as $k) {
            if (!array_key_exists($k, $t)) {
                throw new \InvalidArgumentException("Threshold missing '{$k}'");
            }
        }
        if (!in_array($t['direction'], ['higher_is_better', 'lower_is_better'], true)) {
            throw new \InvalidArgumentException("Invalid direction: {$t['direction']}");
        }
    }

    private function validateRiskScales(array $row): void
    {
        foreach (['default_probability', 'default_impact'] as $k) {
            if (isset($row[$k]) && ($row[$k] < 1 || $row[$k] > 10)) {
                throw new \InvalidArgumentException("Risk {$k} must be between 1 and 10");
            }
        }

        if (isset($row['levels']) && is_array($row['levels'])) {
            $bounds = array_map(fn($level) => (float) ($level['max_score'] ?? 0), $row['levels']);
            $sorted = $bounds;
            sort($sorted);
            if ($sorted !== $bounds || count(array_unique($bounds)) !== count($bounds)) {
                throw new \InvalidArgumentException(
                    "Risk levels for {$row['technical_key']} must be in increasing max_score order without duplicates"
                );
            }
        }
    }
}
