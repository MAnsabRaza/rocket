<?php

namespace App\Http\Controllers\FlinkISO;

use App\Http\Controllers\Controller;
use App\Models\FlinkISO\Record;
use App\Models\FlinkISO\RecordVersion;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Repositories\FlinkISO\RecordRepository;
use App\Services\FlinkISO\WorkflowService;
use App\Services\IsoCatalog\DynamicFormRenderer;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class RecordController extends Controller
{
    public function __construct(private readonly RecordRepository $records, private readonly DynamicFormRenderer $forms, private readonly WorkflowService $workflow) {}

    public function index(Request $request)
    {
        Gate::authorize('admin_iso_records_list');
        $filters = $request->validate(['module_id' => 'nullable|integer', 'standard_id' => 'nullable|integer', 'edition_id' => 'nullable|integer', 'status' => 'nullable|string|max:24', 'department' => 'nullable|string|max:64', 'process' => 'nullable|string|max:64', 'date_from' => 'nullable|date', 'date_to' => 'nullable|date|after_or_equal:date_from']);
        $records = $this->records->getForUser($request->user(), $filters)->paginate(25)->withQueryString();

        return view('flinkiso.records.index', [
            'records' => $records,
            'modules' => IsoCatalogModule::active()->orderBy('technical_key')->get(),
            'standards' => IsoCatalogStandard::active()->orderBy('code')->get(),
            'editions' => IsoCatalogEdition::active()->with('standard')->orderBy('version_year')->orderBy('id')->get(),
        ]);
    }

    public function create(Request $request)
    {
        Gate::authorize('admin_iso_records_manage');
        $request->validate(['module_id' => 'required|integer', 'standard_id' => 'required|integer', 'edition_id' => 'required|integer']);

        return view('flinkiso.records.form', [
            'record' => null,
            'schema' => $this->forms->forModule((int) $request->module_id, app()->getLocale()),
            'standards' => IsoCatalogStandard::active()->get(),
            'modules' => IsoCatalogModule::active()->get(),
            'editionId' => (int) $request->edition_id,
            'moduleId' => (int) $request->module_id,
            'standardId' => (int) $request->standard_id,
        ]);
    }

    public function store(Request $request, RecordRepository $repository)
    {
        $data = $this->validatedPayload($request);
        $record = $repository->create($data, $request->user());
        return redirect()->route('flinkiso.records.show', $record)->with('success', __('flinkiso.records.created'));
    }

    public function show(Record $record)
    {
        Gate::authorize('view', $record);
        $record->load(['module', 'standard', 'edition', 'creator', 'approver', 'responsiblePerson', 'versions.publisher', 'auditEntries.actor']);
        try {
            $schema = $this->forms->forModule($record->module_id, app()->getLocale());
        } catch (\Throwable) {
            $schema = ['locale' => app()->getLocale(), 'direction' => in_array(app()->getLocale(), ['ar', 'ur'], true) ? 'rtl' : 'ltr', 'fields' => []];
        }

        return view('flinkiso.records.show', ['record' => $record, 'schema' => $schema]);
    }

    public function edit(Record $record)
    {
        Gate::authorize('update', $record);

        return view('flinkiso.records.form', [
            'record' => $record,
            'schema' => $this->forms->forModule($record->module_id, app()->getLocale()),
            'standards' => IsoCatalogStandard::active()->get(),
            'modules' => IsoCatalogModule::active()->get(),
            'editionId' => $record->edition_id,
            'moduleId' => $record->module_id,
            'standardId' => $record->standard_id,
        ]);
    }
    public function update(Request $request, Record $record) { $updated=$this->records->update($record,$this->validatedPayload($request,false),$request->user()); return redirect()->route('flinkiso.records.show',$updated)->with('success',__('flinkiso.records.updated')); }

    public function submit(Record $record, Request $request) { return $this->workflowResponse($this->workflow->submit($record,$request->user()),$record); }
    public function review(Record $record, Request $request) { $request->validate(['comment'=>'nullable|string|max:4000']); return $this->workflowResponse($this->workflow->review($record,$request->user(),$request->input('comment')),$record); }
    public function approve(Record $record, Request $request) { $request->validate(['comment'=>'nullable|string|max:4000','override_reason'=>'nullable|string|max:4000']); return $this->workflowResponse($this->workflow->approve($record,$request->user(),$request->input('comment'),$request->input('override_reason')),$record); }
    public function publish(Record $record, Request $request) { return $this->workflowResponse($this->workflow->publish($record,$request->user()),$record); }
    public function archive(Record $record, Request $request) { return $this->workflowResponse($this->workflow->archive($record,$request->user()),$record); }
    public function return(Record $record, Request $request) { $request->validate(['comment'=>'required|string|max:4000']); return $this->workflowResponse($this->workflow->returnForRevision($record,$request->user(),$request->input('comment')),$record); }
    public function versionHistory(Record $record, Request $request)
    {
        $record->loadMissing(['module', 'standard', 'edition']);

        return view('flinkiso.records.versions', ['record' => $record, 'versions' => $this->records->getVersionHistory($record, $request->user())]);
    }
    public function rollback(Record $record, RecordVersion $version, Request $request) { Gate::authorize('admin_iso_records_rollback'); $updated=$this->records->rollbackToVersion($record,$version,$request->user()); return redirect()->route('flinkiso.records.edit',$updated)->with('success',__('flinkiso.records.rollback_created_draft')); }

    private function validatedPayload(Request $request, bool $creating = true): array
    {
        $request->validate(['module_id'=>($creating?'required':'sometimes').'|integer|exists:iso_catalog_modules,id','standard_id'=>($creating?'required':'sometimes').'|integer|exists:iso_catalog_standards,id','edition_id'=>($creating?'required':'sometimes').'|integer|exists:iso_catalog_editions,id','technical_key'=>'nullable|string|max:191','common_department'=>'nullable|string|max:191','common_process'=>'nullable|string|max:191','common_responsible_person'=>'nullable|integer','common_due_date'=>'nullable|date','common_effective_date'=>'nullable|date','common_expiry_date'=>'nullable|date','common_risk_level'=>'nullable|string|max:50','common_version'=>'nullable|string|max:20','record_data'=>'nullable|array']);
        $only = $request->only(['module_id','standard_id','edition_id','technical_key','common_department','common_process','common_responsible_person','common_due_date','common_effective_date','common_expiry_date','common_risk_level','common_version','record_data']);
        // M12.4 R5: reject workflow_only in raw request; ignore system_only; ordinary accepted.
        app(\App\Services\IsoCatalog\WritePolicyEnforcer::class)->assertNoWorkflowOnly($request->all());
        return app(\App\Services\IsoCatalog\WritePolicyEnforcer::class)->sanitize($only);
    }

    private function workflowResponse($result, Record $record)
    {
        if (!$result->success) throw ValidationException::withMessages(['workflow'=>$result->message]);
        return redirect()->route('flinkiso.records.show',$result->record ?: $record)->with('success',$result->message);
    }
}
