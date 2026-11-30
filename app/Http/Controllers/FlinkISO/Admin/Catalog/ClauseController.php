<?php

namespace App\Http\Controllers\FlinkISO\Admin\Catalog;

use App\Http\Requests\FlinkISO\Admin\Catalog\StoreClauseRequest;
use App\Http\Requests\FlinkISO\Admin\Catalog\UpdateClauseRequest;
use App\Http\Requests\FlinkISO\Admin\Catalog\SyncClauseEquivalencesRequest;
use App\Models\IsoCatalogClause;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ClauseController extends CatalogResourceController
{
    protected string $entity = 'clauses';
    protected string $viewKey = 'clauses';
    protected string $titleKey = 'flinkiso_catalog.clauses';
    protected string $routeKey = 'admin.flinkiso.catalog.clauses';
    protected string $identity = 'clause_number';
    protected array $fields = [
        ['name' => 'edition_id', 'type' => 'select', 'options' => 'editions', 'label' => 'flinkiso_catalog.field_labels.edition_id'],
        ['name' => 'clause_number', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.clause_number'],
        ['name' => 'title', 'type' => 'json', 'label' => 'flinkiso_catalog.field_labels.title'],
        ['name' => 'structure_verified_status', 'type' => 'select', 'options' => 'verification_status', 'label' => 'flinkiso_catalog.field_labels.structure_verified_status'],
    ];
    protected array $columns = ['edition_id', 'clause_number', 'title', 'structure_verified_status'];

    public function store(StoreClauseRequest $request) { return $this->storeEntity($request); }
    public function update(UpdateClauseRequest $request, int $id) { return $this->updateEntity($request, $id); }

    public function equivalences(int $clause)
    {
        $this->authorize('admin_iso_catalog_list');
        $record = IsoCatalogClause::with(['edition.standard', 'equivalents.edition'])->findOrFail($clause);
        if (request()->expectsJson()) return response()->json($record->equivalents);
        $clauses = IsoCatalogClause::with('edition.standard')->whereHas('edition', fn($q) => $q->where('standard_id', $record->edition->standard_id)->where('id', '!=', $record->edition_id))->orderBy('clause_number')->get();
        return view('flinkiso.admin.catalog.clauses.equivalences', compact('record', 'clauses'));
    }

    public function syncEquivalences(SyncClauseEquivalencesRequest $request, int $clause)
    {
        $this->authorize('admin_iso_catalog_manage');
        $data = $request->validated();
        $source = IsoCatalogClause::with('edition')->findOrFail($clause);
        $targets = IsoCatalogClause::with('edition')->whereIn('id', collect($data['equivalences'])->pluck('target_clause_id'))->get()->keyBy('id');
        $data['equivalences'] = $data['equivalences'] ?? [];
        foreach ($data['equivalences'] as $row) {
            $target = $targets->get($row['target_clause_id']);
            if (!$target || (int)$target->edition->standard_id !== (int)$source->edition->standard_id || (int)$target->edition_id === (int)$source->edition_id) {
                return back()->withErrors(['equivalences' => __('flinkiso_catalog.invalid_clause_equivalence')]);
            }
        }
        DB::transaction(function () use ($source, $data) {
            DB::table('iso_catalog_clause_equivalences')->where('source_clause_id', $source->id)->delete();
            foreach ($data['equivalences'] as $row) DB::table('iso_catalog_clause_equivalences')->updateOrInsert(
                ['source_clause_id' => $source->id, 'target_clause_id' => $row['target_clause_id']],
                ['equivalence_type' => $row['equivalence_type'], 'notes' => $row['notes'] ?? null, 'created_at' => now(), 'updated_at' => now()]
            );
        });
        return $request->expectsJson() ? response()->json(['message' => __('flinkiso_catalog.updated')]) : back()->with('success', __('flinkiso_catalog.updated'));
    }
}
