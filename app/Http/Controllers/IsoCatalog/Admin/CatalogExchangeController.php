<?php

namespace App\Http\Controllers\IsoCatalog\Admin;

use App\Http\Controllers\Controller;
use App\Models\IsoCatalogClause;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogLookup;
use App\Models\IsoCatalogStandard;
use App\Models\IsoCatalogValidationRule;
use App\Services\IsoCatalog\CatalogDefinitionExchangeService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** M12.8 whole-catalog JSON import/export (admin_iso_catalog_import_export). */
class CatalogExchangeController extends Controller
{
    public function __construct(private readonly CatalogDefinitionExchangeService $exchange) {}

    public function index(Request $request)
    {
        $this->authorize('admin_iso_catalog_import_export');

        $summary = [
            'standards' => IsoCatalogStandard::count(),
            'editions' => IsoCatalogEdition::count(),
            'clauses' => IsoCatalogClause::count(),
            'fields' => IsoCatalogField::count(),
            'lookups' => IsoCatalogLookup::count(),
            'validation_rules' => IsoCatalogValidationRule::count(),
        ];

        if ($request->expectsJson()) return response()->json(['summary' => $summary]);

        return view('iso-catalog.admin.exchange', ['summary' => $summary]);
    }

    public function export(Request $request)
    {
        $this->authorize('admin_iso_catalog_import_export');
        $payload = $this->exchange->export();

        return response()->json($payload, 200, [
            'Content-Disposition' => 'attachment; filename="flinkiso-catalog-' . now()->format('Ymd-His') . '.json"',
        ]);
    }

    public function import(Request $request)
    {
        $this->authorize('admin_iso_catalog_import_export');

        if ($request->hasFile('file')) {
            $request->validate(['file' => ['required', 'file', 'max:10240']]);
            $content = (string) file_get_contents($request->file('file')->getRealPath());
        } else {
            $request->validate(['json_content' => ['required', 'string']]);
            $content = (string) $request->input('json_content');
        }

        try {
            $counts = $this->exchange->import($content, $request->user());
        } catch (ValidationException $e) {
            if ($request->expectsJson()) throw $e;
            return back()->withErrors($e->errors())->withInput();
        }

        if ($request->expectsJson()) return response()->json(['imported' => $counts], 201);

        return redirect()->route('iso-catalog.admin.exchange.index')
            ->with('success', __('flinkiso_catalog.imported', ['count' => $counts['total'] ?? 0]));
    }
}
