<?php

namespace App\Services\IsoCatalog;

use App\Models\IsoCatalogDependency;
use App\Models\IsoCatalogField;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Builds and evaluates a DAG of catalog field dependencies. */
class DependencyEngine
{
    public function __construct(private readonly SafeConditionParser $parser, private readonly ConditionCache $cache) {}

    public function graphFor(iterable $fields): DependencyGraph
    {
        $fields = is_array($fields) ? $fields : iterator_to_array($fields);
        $graph = new DependencyGraph();
        $keys = [];
        foreach ($fields as $field) {
            if (!$field instanceof IsoCatalogField) continue;
            $keys[$field->technical_key] = true;
            $graph->addNode($field->technical_key);
        }

        // `iso_catalog_field_dependencies` pivot (M12.1/M12.2).
        if (Schema::hasTable('iso_catalog_field_dependencies')) {
            foreach ($fields as $field) {
                if (!$field instanceof IsoCatalogField) continue;
                foreach ($field->dependencies ?? [] as $dependency) {
                    $dependsOn = (string)($dependency->technical_key ?? '');
                    if ($dependsOn === '' || !isset($keys[$dependsOn])) continue;
                    $graph->addEdge($field->technical_key, $dependsOn);
                }
            }
        }

        // `iso_catalog_dependencies` declarative M12.8 table.
        if (Schema::hasTable('iso_catalog_dependencies')) {
            $sourceKeys = [];
            $query = DB::table('iso_catalog_dependencies as d')
                ->join('iso_catalog_fields as s', 's.id', '=', 'd.source_field_id')
                ->leftJoin('iso_catalog_fields as t', 't.id', '=', 'd.target_field_id')
                ->where('d.status', 'active')
                ->get(['s.technical_key as source_key', 't.technical_key as target_key']);
            foreach ($query as $row) {
                $source = (string)($row->source_key ?? '');
                $target = (string)($row->target_key ?? '');
                if ($source === '' || !isset($keys[$source])) continue;
                $graph->addEdge($source, $target !== '' && isset($keys[$target]) ? $target : $source);
            }
        }

        $graph->assertAcyclic();
        return $graph;
    }

    /** @return array<string,bool> visibility */
    public function visibility(iterable $fields, array $data, ?string $moduleKey = null): array
    {
        $fields = is_array($fields) ? $fields : iterator_to_array($fields);
        $graph = $this->graphFor($fields);
        $order = $graph->topologicalSort();
        $byKey = [];
        foreach ($fields as $field) if ($field instanceof IsoCatalogField) $byKey[$field->technical_key] = $field;
        $visibility = [];
        foreach ($order as $key) $visibility[$key] = true;

        foreach ($order as $key) {
            $field = $byKey[$key] ?? null;
            // hide `mon_next_calibration_date` when `mon_calibration_result=fail`
            if ($key === 'mon_next_calibration_date' && (string)($data['mon_calibration_result'] ?? '') === 'fail') {
                $visibility[$key] = false;
            }
            // generic hide dependencies from catalog
            foreach ($this->hideRules() as [$sourceKey, $value, $targetKey]) {
                if ((string)($data[$sourceKey] ?? '') === $value) $visibility[$targetKey] = false;
            }
            // visible condition on field
            $vis = (string)($field?->visibility_rule ?? '');
            if ($field instanceof IsoCatalogField && $vis !== '') {
                try { $visibility[$key] = $visibility[$key] && $this->parser->evaluate($vis, $data, $moduleKey); }
                catch (\Throwable $e) { /* keep current */ }
            }
        }
        return $visibility;
    }

    /** @return array<int,array{0:string,1:string,2:string}> */
    private function hideRules(): array
    {
        if (!Schema::hasTable('iso_catalog_dependencies')) return [];
        $rows = DB::table('iso_catalog_dependencies as d')
            ->join('iso_catalog_fields as s', 's.id', '=', 'd.source_field_id')
            ->join('iso_catalog_fields as t', 't.id', '=', 'd.target_field_id')
            ->where('d.status', 'active')->where('d.action', 'hide')
            ->get(['s.technical_key as source_key','t.technical_key as target_key','d.condition_expression']);
        $rules = [];
        foreach ($rows as $row) {
            // evaluate expression separately in visibility; here match simple `field=value`
            $cond = (string)$row->condition_expression;
            if (preg_match('/^([A-Za-z0-9_]+)\s*=\s*([A-Za-z0-9_.-]+)$/', $cond, $m)) $rules[] = [$m[1], $m[2], (string)$row->target_key];
        }
        return $rules;
    }

    /** Apply auto-updates and visibility without persisting. @return array{data:array,visibility:array<string,bool>,applied:array<int,string>} */
    public function apply(iterable $fields, array $data, ?string $moduleKey = null): array
    {
        $fields = is_array($fields) ? $fields : iterator_to_array($fields);
        $applied = [];

        // If common_status changes to approved, auto-set common_approval_date to current timestamp.
        if ((string)($data['common_status'] ?? '') === 'approved' && empty($data['common_approval_date'])) {
            $data['common_approval_date'] = now()->toDateTimeString();
            $applied[] = 'common_approval_date';
        }
        // If mon_calibration_result=fail, hide mon_next_calibration_date.
        $visibility = $this->visibility($fields, $data, $moduleKey);
        return ['data' => $data, 'visibility' => $visibility, 'applied' => $applied];
    }
}
