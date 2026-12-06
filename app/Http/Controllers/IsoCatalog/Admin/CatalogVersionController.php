<?php

namespace App\Http\Controllers\IsoCatalog\Admin;

use App\Http\Controllers\Controller;
use App\Models\IsoCatalogStandard;
use App\Models\IsoCatalogVersion;
use App\Models\IsoCatalogVersionComment;
use App\Services\IsoCatalog\CatalogVersionService;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** M12.8 catalog version history, publish/retire and Quality Manager review. */
class CatalogVersionController extends Controller
{
    public function __construct(private readonly CatalogVersionService $versions) {}

    public function index(Request $request)
    {
        $this->authorize('admin_iso_catalog_list');

        $query = IsoCatalogVersion::with(['standard', 'publisher']);
        if ($request->filled('status')) $query->where('status', $request->query('status'));
        if ($request->filled('standard_id')) $query->where('standard_id', $request->query('standard_id'));

        $rows = $query->orderByDesc('id')->paginate(min(max((int) $request->query('per_page', 25), 1), 100))->withQueryString();
        $rows->getCollection()->transform(function (IsoCatalogVersion $version) {
            $version->setAttribute('comments_count', IsoCatalogVersionComment::where('version_id', $version->id)->count());
            return $version;
        });

        if ($request->expectsJson()) return response()->json($rows);

        return view('iso-catalog.admin.versions.index', [
            'rows' => $rows,
            'standards' => IsoCatalogStandard::orderBy('code')->get(),
        ]);
    }

    public function create(Request $request)
    {
        $this->authorize('admin_iso_catalog_manage');

        if ($request->expectsJson()) {
            return response()->json(['standards' => IsoCatalogStandard::orderBy('code')->get(['id', 'code', 'title'])]);
        }

        return view('iso-catalog.admin.versions.create', [
            'standards' => IsoCatalogStandard::orderBy('code')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('admin_iso_catalog_manage');
        $data = $request->validate([
            'standard_id' => ['required', 'integer', 'exists:iso_catalog_standards,id'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $standard = IsoCatalogStandard::findOrFail($data['standard_id']);
        $version = $this->versions->createDraft($standard, $request->user(), $data['notes'] ?? null);

        if ($request->expectsJson()) return response()->json(['data' => $version], 201);

        return redirect()->route('iso-catalog.admin.versions.show', $version->id)
            ->with('success', __('flinkiso_catalog.created'));
    }

    public function show(Request $request, int $version)
    {
        $this->authorize('admin_iso_catalog_list');
        $record = IsoCatalogVersion::with(['standard', 'publisher'])->findOrFail($version);
        $record->setRelation('comments', IsoCatalogVersionComment::with('user')->where('version_id', $record->id)->orderBy('id')->get());

        if ($request->expectsJson()) return response()->json(['data' => $record]);

        return view('iso-catalog.admin.versions.show', [
            'record' => $record,
            'users' => User::orderBy('full_name')->get(),
        ]);
    }

    public function publish(Request $request, int $version)
    {
        $this->authorize('admin_iso_catalog_publish');
        $data = $request->validate([
            'confirmed_by' => ['required', 'integer', 'exists:users,id'],
            'note' => ['nullable', 'string', 'max:5000'],
        ]);

        $record = IsoCatalogVersion::findOrFail($version);
        $confirmer = User::findOrFail($data['confirmed_by']);
        $published = $this->versions->publish($record, $request->user(), $confirmer, $data['note'] ?? null);

        if ($request->expectsJson()) return response()->json(['data' => $published]);

        return redirect()->route('iso-catalog.admin.versions.show', $published->id)
            ->with('success', __('flinkiso_catalog.published'));
    }

    public function retire(Request $request, int $version)
    {
        $this->authorize('admin_iso_catalog_publish');
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:5000']]);

        $record = IsoCatalogVersion::findOrFail($version);
        $retired = $this->versions->retire($record, $request->user(), $data['reason'] ?? null);

        if ($request->expectsJson()) return response()->json(['data' => $retired]);

        return redirect()->route('iso-catalog.admin.versions.show', $retired->id)
            ->with('success', __('flinkiso_catalog.retired'));
    }

    public function comment(Request $request, int $version)
    {
        $this->authorize('admin_iso_catalog_review');
        $data = $request->validate([
            'comment' => ['required', 'string', 'max:5000'],
            'action' => ['sometimes', Rule::in(['comment', 'return'])],
        ]);

        $record = IsoCatalogVersion::findOrFail($version);
        $comment = $this->versions->addComment($record, $request->user(), $data['action'] ?? 'comment', $data['comment']);

        if ($request->expectsJson()) return response()->json(['data' => $comment], 201);

        return redirect()->route('iso-catalog.admin.versions.show', $record->id)
            ->with('success', __('flinkiso_catalog.created'));
    }

    public function returnToAdmin(Request $request, int $version)
    {
        $this->authorize('admin_iso_catalog_review');
        $data = $request->validate(['comment' => ['required', 'string', 'max:5000']]);

        $record = IsoCatalogVersion::findOrFail($version);
        $comment = $this->versions->addComment($record, $request->user(), 'return', $data['comment']);

        if ($request->expectsJson()) return response()->json(['data' => $comment, 'status' => 'returned'], 201);

        return redirect()->route('iso-catalog.admin.versions.show', $record->id)
            ->with('success', __('flinkiso_catalog.updated'));
    }
}
