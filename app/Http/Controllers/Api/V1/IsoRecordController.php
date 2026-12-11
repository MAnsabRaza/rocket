<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\FlinkISO\Record;
use App\Repositories\FlinkISO\RecordRepository;
use App\Services\IsoCatalog\WritePolicyEnforcer;
use Illuminate\Http\Request;

class IsoRecordController extends Controller
{
    public function store(Request $request, RecordRepository $records, WritePolicyEnforcer $writePolicy)
    {
        $request->validate([
            'module_id' => 'required|integer|exists:iso_catalog_modules,id',
            'standard_id' => 'required|integer|exists:iso_catalog_standards,id',
            'edition_id' => 'required|integer|exists:iso_catalog_editions,id',
            'technical_key' => 'nullable|string|max:191',
            'common_department' => 'nullable|string|max:191',
            'common_process' => 'nullable|string|max:191',
            'common_responsible_person' => 'nullable|integer',
            'common_due_date' => 'nullable|date',
            'common_effective_date' => 'nullable|date',
            'common_expiry_date' => 'nullable|date',
            'common_risk_level' => 'nullable|string|max:50',
            'common_version' => 'nullable|string|max:20',
            'record_data' => 'required|array',
        ]);

        $payload = $writePolicy->sanitize($request->only([
            'module_id', 'standard_id', 'edition_id', 'technical_key', 'common_department', 'common_process',
            'common_responsible_person', 'common_due_date', 'common_effective_date', 'common_expiry_date',
            'common_risk_level', 'common_version', 'record_data',
        ]));
        $record = $records->create($payload, $request->user());

        return response()->json(['success' => true, 'data' => $this->recordPayload($record)], 201);
    }

    public function update(Request $request, Record $record, RecordRepository $records, WritePolicyEnforcer $writePolicy)
    {
        $request->validate([
            'record_data' => 'sometimes|array',
            'common_department' => 'sometimes|nullable|string|max:191',
            'common_process' => 'sometimes|nullable|string|max:191',
            'common_responsible_person' => 'sometimes|nullable|integer',
            'common_due_date' => 'sometimes|nullable|date',
            'common_effective_date' => 'sometimes|nullable|date',
            'common_expiry_date' => 'sometimes|nullable|date',
            'common_risk_level' => 'sometimes|nullable|string|max:50',
            'common_version' => 'sometimes|nullable|string|max:20',
        ]);

        $payload = $writePolicy->sanitize($request->only([
            'record_data', 'common_department', 'common_process', 'common_responsible_person',
            'common_due_date', 'common_effective_date', 'common_expiry_date', 'common_risk_level', 'common_version',
        ]));
        $updated = $records->update($record, $payload, $request->user());

        return response()->json(['success' => true, 'data' => $this->recordPayload($updated)], 200);
    }

    private function recordPayload(Record $record): array
    {
        return [
            'id' => $record->id,
            'technical_key' => $record->technical_key,
            'module_id' => $record->module_id,
            'standard_id' => $record->standard_id,
            'edition_id' => $record->edition_id,
            'status' => $record->status,
            'record_data' => $record->record_data,
        ];
    }
}
