<?php

namespace App\Services\IsoCatalog;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * M14.1 read-only legacy data classifier.
 *
 * It reads the legacy iso_overlay_* and iso_content_* tables, builds the M11
 * §8.3/§8.4 inventory (record counts, dates, created_by, technical keys and
 * department/process assignments) and assigns A/B/C/D using M11 §8.2. The
 * explicit §8.4 decisions are kept in config and take precedence; the conflict
 * is documented in docs/M14.1_Classification_Criteria.md.
 *
 * This class issues SELECTs only. It never inserts, updates, deletes, archives
 * or migrates any row.
 */
class LegacyDataClassifier
{
    public const CATEGORIES = ['A', 'B', 'C', 'D'];

    public function __construct(
        private ?string $connection = null,
        private ?MigrationReportWriter $writer = null,
    ) {}

    /**
     * Read the legacy tables and return a complete classification report.
     *
     * @return array<string, mixed>
     */
    public function classify(): array
    {
        $connectionName = $this->connection ?: config('iso_catalog_migration.source_connection') ?: config('database.default');
        $connection = DB::connection($connectionName);
        $warnings = [];

        $overlays = $this->rows($connection, 'iso_overlays', $warnings);
        $versions = $this->rows($connection, 'iso_overlay_versions', $warnings);
        $items = $this->rows($connection, 'iso_overlay_items', $warnings);
        $assignments = $this->rows($connection, 'iso_overlay_assignments', $warnings);

        $contentTables = [
            'iso_content_workflows',
            'iso_content_checklists',
            'iso_content_kpis',
            'iso_content_risks',
            'iso_content_forms',
        ];
        $content = [];
        foreach ($contentTables as $table) {
            $content[$table] = $this->rows($connection, $table, $warnings);
        }

        $overlaysById = [];
        foreach ($overlays as $overlay) {
            $overlaysById[(int) $overlay->id] = $overlay;
        }

        $versionsByOverlay = [];
        $versionsById = [];
        foreach ($versions as $version) {
            $versionsByOverlay[(int) $version->overlay_id][] = $version;
            $versionsById[(int) $version->id] = $version;
        }

        $itemsByVersion = [];
        foreach ($items as $item) {
            $itemsByVersion[(int) $item->version_id][] = $item;
        }

        $assignmentsByOverlay = [];
        foreach ($assignments as $assignment) {
            $assignmentsByOverlay[(int) $assignment->overlay_id][] = $assignment;
        }

        $referencedBy = [];
        foreach ($items as $item) {
            if (($item->ref_source ?? null) !== 'library' || empty($item->ref_table) || empty($item->ref_id)) {
                continue;
            }
            $referencedBy[(string) $item->ref_table][(string) $item->ref_id][] = [
                'module' => 'iso_overlay_items',
                'record_id' => $item->id,
                'technical_key' => (string) $item->key,
            ];
        }

        $userIds = [];
        foreach ([$overlays, $versions, $assignments] as $collection) {
            foreach ($collection as $row) {
                foreach (['created_by', 'assigned_by', 'published_by'] as $column) {
                    if (!empty($row->{$column})) {
                        $userIds[] = (int) $row->{$column};
                    }
                }
            }
        }
        foreach ($content as $rows) {
            foreach ($rows as $row) {
                if (!empty($row->created_by)) {
                    $userIds[] = (int) $row->created_by;
                }
            }
        }
        $userNames = $this->userNames($connection, array_values(array_unique($userIds)), $warnings);

        $records = [];

        // 1. Overlays.
        $overlayCategory = [];
        foreach ($overlays as $overlay) {
            $overlayVersions = $versionsByOverlay[(int) $overlay->id] ?? [];
            $overlayAssignments = $assignmentsByOverlay[(int) $overlay->id] ?? [];
            $published = 0;
            $drafts = 0;
            $itemCount = 0;
            foreach ($overlayVersions as $version) {
                if (($version->status ?? null) === 'published') {
                    $published++;
                }
                if (($version->status ?? null) === 'draft') {
                    $drafts++;
                }
                $itemCount += count($itemsByVersion[(int) $version->id] ?? []);
            }

            $record = $this->record([
                'module' => 'iso_overlays',
                'record_id' => $overlay->id,
                'technical_key' => (string) $overlay->code,
                'base_key' => (string) $overlay->code,
                'created_at' => $overlay->created_at ?? null,
                'created_by' => $overlay->created_by ?? null,
                'created_by_name' => $this->userName($userNames, $overlay->created_by ?? null),
                'is_active' => (bool) ($overlay->is_active ?? false),
                'assignments' => $this->assignmentRows($overlayAssignments),
                'referenced_by' => [],
                'generic_content' => str_starts_with(strtolower((string) $overlay->code), 'default_'),
                'empty_draft' => $published === 0 && $drafts <= 1 && $itemCount === 0,
                'meta' => [
                    'versions' => count($overlayVersions),
                    'published_versions' => $published,
                    'draft_versions' => $drafts,
                    'items' => $itemCount,
                ],
            ]);
            $record = $this->classifyRecord($record);
            $overlayCategory[(int) $overlay->id] = $record['category'];
            $records[] = $record;
        }

        // 2. Overlay versions.
        $versionCategory = [];
        foreach ($versions as $version) {
            $overlay = $overlaysById[(int) $version->overlay_id] ?? null;
            $code = (string) ($overlay->code ?? ('overlay-' . $version->overlay_id));
            $record = $this->record([
                'module' => 'iso_overlay_versions',
                'record_id' => $version->id,
                'technical_key' => $code . ' v' . $version->version_no,
                'base_key' => $code,
                'created_at' => $version->created_at ?? null,
                'created_by' => $version->created_by ?? ($overlay->created_by ?? null),
                'created_by_name' => $this->userName($userNames, $version->created_by ?? ($overlay->created_by ?? null)),
                'is_active' => ($version->status ?? null) === 'published',
                'parent_id' => $version->overlay_id,
                'parent_key' => $code,
                'parent_category' => $overlayCategory[(int) $version->overlay_id] ?? null,
                'assignments' => [],
                'referenced_by' => [],
                'generic_content' => false,
                'empty_draft' => false,
                'meta' => ['status' => $version->status ?? null, 'version_no' => $version->version_no ?? null],
            ]);
            $record = $this->classifyRecord($record);
            $versionCategory[(int) $version->id] = $record['category'];
            $records[] = $record;
        }

        // 3. Overlay items.
        foreach ($items as $item) {
            $version = $versionsById[(int) $item->version_id] ?? null;
            $overlay = $version ? ($overlaysById[(int) $version->overlay_id] ?? null) : null;
            $code = (string) ($overlay->code ?? ('overlay-' . ($version->overlay_id ?? '?')));
            $record = $this->record([
                'module' => 'iso_overlay_items',
                'record_id' => $item->id,
                'technical_key' => $code . ' v' . ($version->version_no ?? '?') . ' / ' . $item->key,
                'base_key' => $code,
                'created_at' => $item->created_at ?? null,
                'created_by' => $version->created_by ?? ($overlay->created_by ?? null),
                'created_by_name' => $this->userName($userNames, $version->created_by ?? ($overlay->created_by ?? null)),
                'is_active' => ($version->status ?? null) === 'published',
                'parent_id' => $item->version_id,
                'parent_key' => $code,
                'parent_category' => $versionCategory[(int) $item->version_id] ?? null,
                'assignments' => [],
                'referenced_by' => [],
                'generic_content' => false,
                'empty_draft' => false,
                'meta' => ['type' => $item->type ?? null, 'ref_source' => $item->ref_source ?? null],
            ]);
            $records[] = $this->classifyRecord($record);
        }

        // 4. Overlay assignments.
        foreach ($assignments as $assignment) {
            $overlay = $overlaysById[(int) $assignment->overlay_id] ?? null;
            $code = (string) ($overlay->code ?? ('overlay-' . $assignment->overlay_id));
            $record = $this->record([
                'module' => 'iso_overlay_assignments',
                'record_id' => $assignment->id,
                'technical_key' => $code . ' -> ' . $assignment->target_type . ':' . $assignment->target_ref,
                'base_key' => $code,
                'created_at' => $assignment->created_at ?? null,
                'created_by' => $assignment->assigned_by ?? null,
                'created_by_name' => $this->userName($userNames, $assignment->assigned_by ?? null),
                'is_active' => (bool) ($assignment->is_active ?? false),
                'parent_id' => $assignment->overlay_id,
                'parent_key' => $code,
                'parent_category' => $overlayCategory[(int) $assignment->overlay_id] ?? null,
                'assignments' => [[
                    'target_type' => (string) $assignment->target_type,
                    'target_ref' => (string) $assignment->target_ref,
                    'is_active' => (bool) ($assignment->is_active ?? false),
                ]],
                'referenced_by' => [],
                'generic_content' => false,
                'empty_draft' => false,
                'meta' => ['target_type' => $assignment->target_type, 'target_ref' => $assignment->target_ref],
            ]);
            $records[] = $this->classifyRecord($record);
        }

        // 5. Content library.
        foreach ($content as $table => $rows) {
            foreach ($rows as $row) {
                $key = (string) ($row->technical_key ?? ('id-' . $row->id));
                $record = $this->record([
                    'module' => $table,
                    'record_id' => $row->id,
                    'technical_key' => $key,
                    'base_key' => $key,
                    'created_at' => $row->created_at ?? null,
                    'created_by' => $row->created_by ?? null,
                    'created_by_name' => $this->userName($userNames, $row->created_by ?? null),
                    'is_active' => (bool) ($row->is_active ?? false),
                    'assignments' => [],
                    'referenced_by' => $referencedBy[$table][(string) $row->id] ?? [],
                    'generic_content' => true,
                    'empty_draft' => false,
                    'meta' => [],
                ]);
                $records[] = $this->classifyRecord($record);
            }
        }

        return $this->buildReport($records, $connectionName, $connection->getDatabaseName(), $warnings);
    }

    /**
     * Classify an already-normalised record set. This is the unit-testable
     * core and performs no database access.
     *
     * @param array<int, array<string, mixed>> $records
     * @return array<string, mixed>
     */
    public function classifyRecords(array $records): array
    {
        $classified = [];
        foreach ($records as $record) {
            $classified[] = $this->classifyRecord($this->record($record));
        }

        return $this->buildReport($classified, 'memory', null, []);
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public function classifyRecord(array $record): array
    {
        $record = $this->record($record);
        $knownKey = (string) ($record['base_key'] ?: $record['technical_key']);
        $known = (array) config('iso_catalog_migration.known_classifications', []);
        $known = $known[$knownKey] ?? null;

        if (is_array($known) && in_array($known['category'] ?? null, self::CATEGORIES, true)) {
            $record['category'] = $known['category'];
            $record['evidence'][] = 'known_classification';
            $record['reasons'][] = (string) ($known['basis'] ?? 'Explicit frozen classification.');

            return $this->finishRecord($record);
        }

        if (in_array($record['parent_category'] ?? null, self::CATEGORIES, true)) {
            $record['category'] = $record['parent_category'];
            $record['evidence'][] = 'inherited_parent';
            $record['reasons'][] = 'Inherits the classification of its parent legacy record.';

            return $this->finishRecord($record);
        }

        $key = (string) $record['technical_key'];
        $testLike = $this->matchesAny($key, (array) config('iso_catalog_migration.test_key_patterns', []));
        $demoLike = $this->matchesAny($key, (array) config('iso_catalog_migration.demo_key_patterns', []));
        $operationalAssignment = $this->hasOperationalAssignment($record['assignments']);
        $referenced = count($record['referenced_by']) > 0;
        $createdByUser = $record['created_by'] !== null && $record['created_by'] !== '' && (int) $record['created_by'] !== 0;
        $genericContent = (bool) $record['generic_content'];
        $emptyDraft = (bool) $record['empty_draft'];

        if ($testLike) {
            $record['evidence'][] = 'test_like_key';
        }
        if ($demoLike) {
            $record['evidence'][] = 'demo_like_key';
        }
        if ($operationalAssignment) {
            $record['evidence'][] = 'operational_assignment';
        }
        if ($referenced) {
            $record['evidence'][] = 'referenced_by_other_record';
        }
        if ($createdByUser) {
            $record['evidence'][] = 'created_by_user';
        }
        if ($genericContent) {
            $record['evidence'][] = 'generic_content';
        }
        if ($emptyDraft) {
            $record['evidence'][] = 'empty_draft';
        }

        if ($emptyDraft && !$operationalAssignment && !$referenced && !$testLike) {
            $record['category'] = 'D';
            $record['reasons'][] = 'Empty draft with no operational link: insufficient evidence, treated as C until confirmed.';
        } elseif ($operationalAssignment || $referenced || $createdByUser) {
            $record['category'] = 'C';
            $record['reasons'][] = 'Linked to a real user, department, process or another record.';
        } elseif ($testLike) {
            $record['category'] = 'A';
            $record['reasons'][] = 'Test-like key with no operational link.';
        } elseif ($demoLike) {
            $record['category'] = 'B';
            $record['reasons'][] = 'Demo/training key with no operational link.';
        } elseif ($genericContent) {
            $record['category'] = 'C';
            $record['reasons'][] = 'Generic intended content; M11 treats the default content pack as production/operational.';
        } else {
            $record['category'] = 'D';
            $record['evidence'][] = 'no_positive_evidence';
            $record['reasons'][] = 'Insufficient evidence: treated as C until confirmed in writing.';
        }

        return $this->finishRecord($record);
    }

    /**
     * Export the classification report. Only reads; the writer writes a file
     * under storage/app/reports/migration.
     */
    public function export(string $format): string
    {
        $report = $this->classify();
        $columns = [
            'module', 'record_id', 'technical_key', 'category', 'created_at',
            'created_by', 'created_by_name', 'is_active', 'assignments',
            'referenced_by', 'evidence', 'reasons', 'meta',
        ];
        $rows = [];
        foreach ($report['records'] as $record) {
            $rows[] = [
                'module' => $record['module'],
                'record_id' => $record['record_id'],
                'technical_key' => $record['technical_key'],
                'category' => $record['category'],
                'created_at' => $record['created_at'],
                'created_by' => $record['created_by'],
                'created_by_name' => $record['created_by_name'],
                'is_active' => $record['is_active'],
                'assignments' => $this->formatAssignments($record['assignments']),
                'referenced_by' => $this->formatReferences($record['referenced_by']),
                'evidence' => implode(', ', $record['evidence']),
                'reasons' => implode(' ', $record['reasons']),
                'meta' => $record['meta'],
            ];
        }

        $summary = [
            'Report' => 'M14.1 Legacy Data Classification',
            'Read only' => 'yes',
            'Connection' => $report['connection'],
            'Database' => $report['database'] ?? '(not applicable)',
            'Total records' => $report['total_records'],
            'Category A - Demo/test' => $report['categories']['A'],
            'Category B - Training' => $report['categories']['B'],
            'Category C - Production/operational' => $report['categories']['C'],
            'Category D - Unknown' => $report['categories']['D'],
        ];

        return $this->writer()->write(
            'm14-1-legacy-classification',
            'M14.1 Legacy Data Classification Report',
            $columns,
            $rows,
            $format,
            $summary,
            $report['notes'] ?? []
        );
    }

    /** @return array<string, mixed> */
    private function record(array $record): array
    {
        return $record + [
            'module' => 'unknown',
            'record_id' => null,
            'technical_key' => '',
            'base_key' => '',
            'created_at' => null,
            'created_by' => null,
            'created_by_name' => null,
            'is_active' => null,
            'parent_id' => null,
            'parent_key' => null,
            'parent_category' => null,
            'assignments' => [],
            'referenced_by' => [],
            'generic_content' => false,
            'empty_draft' => false,
            'meta' => [],
            'category' => null,
            'evidence' => [],
            'reasons' => [],
        ];
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    private function finishRecord(array $record): array
    {
        $record['evidence'] = array_values(array_unique($record['evidence']));
        $record['reasons'] = array_values(array_unique($record['reasons']));
        $record['created_by_name'] = $record['created_by_name'] ?: ($record['created_by'] === null ? 'System (NULL)' : null);

        return $record;
    }

    /**
     * @param array<int, array<string, mixed>> $records
     * @return array<string, mixed>
     */
    private function buildReport(array $records, string $connection, ?string $database, array $warnings): array
    {
        $categories = array_fill_keys(self::CATEGORIES, 0);
        $tables = [];
        $notes = [
            'Read-only classification: the classifier issues SELECT statements only.',
            'M11 §8.2 generic rules are applied; explicit M11 §8.4 decisions in config/iso_catalog_migration.php take precedence.',
        ];
        foreach ($warnings as $warning) {
            $notes[] = $warning;
        }

        foreach ($records as $record) {
            $category = in_array($record['category'] ?? null, self::CATEGORIES, true) ? $record['category'] : 'D';
            $categories[$category]++;

            $module = (string) $record['module'];
            if (!isset($tables[$module])) {
                $tables[$module] = [
                    'module' => $module,
                    'total' => 0,
                    'categories' => array_fill_keys(self::CATEGORIES, 0),
                    'first_created' => null,
                    'last_created' => null,
                ];
            }
            $tables[$module]['total']++;
            $tables[$module]['categories'][$category]++;

            $created = $record['created_at'];
            if ($created !== null && $created !== '') {
                $created = (string) $created;
                if ($tables[$module]['first_created'] === null || $created < $tables[$module]['first_created']) {
                    $tables[$module]['first_created'] = $created;
                }
                if ($tables[$module]['last_created'] === null || $created > $tables[$module]['last_created']) {
                    $tables[$module]['last_created'] = $created;
                }
            }
        }

        ksort($tables);

        return [
            'generated_at' => now()->toIso8601String(),
            'connection' => $connection,
            'database' => $database,
            'read_only' => true,
            'total_records' => count($records),
            'categories' => $categories,
            'tables' => array_values($tables),
            'records' => $records,
            'notes' => $notes,
        ];
    }

    /** @return array<int, object> */
    private function rows($connection, string $table, array &$warnings): array
    {
        try {
            if (!$connection->getSchemaBuilder()->hasTable($table)) {
                $warnings[] = "Table {$table} is missing; it was skipped.";

                return [];
            }

            return $connection->table($table)->orderBy('id')->get()->all();
        } catch (Throwable $e) {
            $warnings[] = "Table {$table} could not be read: " . $e->getMessage();

            return [];
        }
    }

    /** @return array<int, array{target_type:string,target_ref:string,is_active:bool}> */
    private function assignmentRows(array $assignments): array
    {
        $rows = [];
        foreach ($assignments as $assignment) {
            $rows[] = [
                'target_type' => (string) $assignment->target_type,
                'target_ref' => (string) $assignment->target_ref,
                'is_active' => (bool) ($assignment->is_active ?? false),
            ];
        }

        return $rows;
    }

    /**
     * @param array<int, array{target_type:string,target_ref:string,is_active:bool}> $assignments
     */
    private function hasOperationalAssignment(array $assignments): bool
    {
        foreach ($assignments as $assignment) {
            if (in_array($assignment['target_type'] ?? null, ['organization', 'department', 'process', 'entity'], true)) {
                return true;
            }
        }

        return false;
    }

    private function matchesAny(string $key, array $patterns): bool
    {
        $lower = strtolower(trim($key));
        if ($lower === '') {
            return false;
        }

        $tokens = preg_split('/[^a-z0-9]+/', $lower) ?: [];
        foreach ($patterns as $pattern) {
            $pattern = strtolower((string) $pattern);
            if ($pattern === '') {
                continue;
            }
            if (str_ends_with($pattern, '-')) {
                if (str_starts_with($lower, $pattern)) {
                    return true;
                }
                continue;
            }
            if (in_array($pattern, $tokens, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, string> */
    private function userNames($connection, array $ids, array &$warnings): array
    {
        if ($ids === []) {
            return [];
        }

        try {
            if (!$connection->getSchemaBuilder()->hasTable('users')) {
                return [];
            }
            $columns = $connection->getSchemaBuilder()->getColumnListing('users');
            $nameColumn = in_array('full_name', $columns, true) ? 'full_name' : (in_array('name', $columns, true) ? 'name' : null);
            if ($nameColumn === null) {
                return [];
            }

            return $connection->table('users')->whereIn('id', $ids)->pluck($nameColumn, 'id')->all();
        } catch (Throwable $e) {
            $warnings[] = 'User names could not be resolved: ' . $e->getMessage();

            return [];
        }
    }

    private function userName(array $names, mixed $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }

        return $names[(int) $id] ?? null;
    }

    private function formatAssignments(array $assignments): string
    {
        $parts = [];
        foreach ($assignments as $assignment) {
            $parts[] = ($assignment['target_type'] ?? '') . ':' . ($assignment['target_ref'] ?? '')
                . (!empty($assignment['is_active']) ? ' [active]' : ' [inactive]');
        }

        return implode('; ', $parts);
    }

    private function formatReferences(array $references): string
    {
        $parts = [];
        foreach ($references as $reference) {
            $parts[] = ($reference['module'] ?? '') . '#' . ($reference['record_id'] ?? '');
        }

        return implode('; ', $parts);
    }

    private function writer(): MigrationReportWriter
    {
        return $this->writer ??= new MigrationReportWriter();
    }
}
