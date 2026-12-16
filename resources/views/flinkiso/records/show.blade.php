@php
    $locale = app()->getLocale();
    $dir = in_array($locale, ['ar', 'ur'], true) ? 'rtl' : 'ltr';
    $status = (string) $record->status;
    $statusClass = function (string $value) {
        return match ($value) {
            'submitted' => 'badge-info',
            'reviewed' => 'badge-primary',
            'approved', 'published' => 'badge-success',
            'archived' => 'badge-dark',
            'returned' => 'badge-warning',
            default => 'badge-secondary',
        };
    };
    $statusLabel = function (string $value) {
        return match ($value) {
            'draft' => __('flinkiso_catalog.draft'),
            'returned' => __('flinkiso_catalog.returned'),
            'published' => __('iso_overlay.status_published'),
            'archived' => __('iso_overlay.status_archived'),
            default => ucfirst($value),
        };
    };
    $localized = function ($value) use ($locale) {
        if (is_array($value)) {
            return (string) ($value[$locale] ?? $value['en'] ?? (reset($value) ?: ''));
        }
        return (string) $value;
    };
    $schemaFields = $schema['fields'] ?? [];
    $columnMap = [
        'common_status' => 'status',
        'common_department' => 'common_department',
        'common_process' => 'common_process',
        'common_responsible_person' => 'common_responsible_person',
        'common_due_date' => 'common_due_date',
        'common_effective_date' => 'common_effective_date',
        'common_expiry_date' => 'common_expiry_date',
        'common_created_date' => 'common_created_date',
        'common_created_by' => 'common_created_by',
        'common_approved_by' => 'common_approved_by',
        'common_approval_date' => 'common_approval_date',
        'common_version' => 'common_version',
        'common_risk_level' => 'common_risk_level',
    ];
    $rawValue = function (array $field) use ($record, $columnMap) {
        $key = $field['technical_key'] ?? '';
        if (isset($columnMap[$key])) {
            $value = $record->getAttribute($columnMap[$key]);
            if ($value !== null) {
                return $value;
            }
        }
        return data_get($record->record_data, $key);
    };
    $formatValue = function (array $field, $value) use ($record, $statusLabel) {
        $key = $field['technical_key'] ?? '';
        $type = (string) ($field['data_type'] ?? '');
        if ($key === 'common_created_by') {
            return $record->creator?->full_name ?? ($value !== null && $value !== '' ? (string) $value : '—');
        }
        if ($key === 'common_approved_by') {
            return $record->approver?->full_name ?? ($value !== null && $value !== '' ? (string) $value : '—');
        }
        if ($key === 'common_responsible_person') {
            return $record->responsiblePerson?->full_name ?? ($value !== null && $value !== '' ? (string) $value : '—');
        }
        if ($key === 'common_status') {
            return $statusLabel((string) $value);
        }
        if ($value instanceof \DateTimeInterface) {
            return $type === 'datetime' ? $value->format('Y-m-d H:i') : $value->format('Y-m-d');
        }
        if ($type === 'boolean') {
            return in_array($value, [true, 1, '1', 'true'], true) ? __('flinkiso_catalog.yes') : __('flinkiso_catalog.no');
        }
        if ($value === null || $value === '' || $value === []) {
            return '—';
        }
        if (!empty($field['lookup']['values']) && is_array($field['lookup']['values'])) {
            foreach ($field['lookup']['values'] as $option) {
                if ((string) ($option['value'] ?? '') === (string) $value) {
                    return (string) ($option['label'] ?? $value);
                }
            }
        }
        if (str_starts_with($type, 'relation:users') && is_numeric($value)) {
            $name = \App\User::query()->whereKey((int) $value)->value('full_name');
            return $name ?: (string) $value;
        }
        return (string) $value;
    };
    $user = auth()->user();
    $canSubmit = $user && $user->can('admin_iso_records_submit');
    $canReview = $user && $user->can('admin_iso_records_review');
    $canApprove = $user && $user->can('admin_iso_records_approve');
    $canPublish = $user && $user->can('admin_iso_records_publish');
    $canManage = $user && $user->can('admin_iso_records_manage');
    $canReturn = $canReview || $canApprove;
    $isCreator = $user && $record->common_created_by !== null && (int) $record->common_created_by === (int) $user->getAuthIdentifier();
    $canOverrideSelfApproval = $user && $user->can('admin_iso_records_approve_override');
    $hasWorkflowAction =
        ($status === 'draft' && $canSubmit)
        || ($status === 'submitted' && ($canReview || $canReturn))
        || ($status === 'reviewed' && ($canApprove || $canReturn))
        || ($status === 'approved' && ($canPublish || $canReturn))
        || ($status === 'published' && $canPublish);
@endphp

@extends('admin.layouts.app')

@section('content')
    <div class="flinkiso-records-admin" dir="{{ $dir }}">
        <section class="section">
            <div class="section-header d-flex justify-content-between align-items-center flex-wrap">
                <h1 class="mb-0">
                    ISO Record <bdi>{{ $record->technical_key }}</bdi>
                    <span class="badge {{ $statusClass($status) }} ml-2">{{ $statusLabel($status) }}</span>
                </h1>
                <div class="section-header-button">
                    <a href="{{ route('flinkiso.records.index') }}" class="btn btn-light">{{ __('flinkiso_catalog.back') }}</a>
                    @if ($canManage && in_array($status, ['draft', 'returned'], true))
                        <a href="{{ route('flinkiso.records.edit', $record) }}" class="btn btn-warning">{{ __('flinkiso_catalog.edit') }}</a>
                    @endif
                    <a href="{{ route('flinkiso.records.versions', $record) }}" class="btn btn-outline-primary">{{ __('iso_overlay.versions') }}</a>
                </div>
            </div>

            <div class="section-body">
                @include('flinkiso.records._messages')

                <div class="row">
                    <div class="col-lg-8">
                        <div class="card">
                            <div class="card-header">
                                <h4>Record details</h4>
                            </div>
                            <div class="card-body">
                                <dl class="row mb-0">
                                    <dt class="col-sm-3">{{ __('flinkiso_catalog.field_labels.technical_key') }}</dt>
                                    <dd class="col-sm-9"><bdi>{{ $record->technical_key }}</bdi></dd>
                                    <dt class="col-sm-3">{{ __('flinkiso_catalog.modules') }}</dt>
                                    <dd class="col-sm-9">
                                        {{ $record->module ? $localized($record->module->name) : '—' }}
                                        @if ($record->module)
                                            <span class="text-muted">({{ $record->module->technical_key }})</span>
                                        @endif
                                    </dd>
                                    <dt class="col-sm-3">{{ __('flinkiso_catalog.standards') }}</dt>
                                    <dd class="col-sm-9">
                                        {{ $record->standard?->code ?? '—' }}
                                        @if ($record->standard?->title)
                                            — {{ $record->standard->title }}
                                        @endif
                                    </dd>
                                    <dt class="col-sm-3">{{ __('flinkiso_catalog.editions') }}</dt>
                                    <dd class="col-sm-9">{{ $record->edition?->version_year ?? '—' }}</dd>
                                    <dt class="col-sm-3">{{ __('flinkiso_catalog.field_labels.status') }}</dt>
                                    <dd class="col-sm-9"><span class="badge {{ $statusClass($status) }}">{{ $statusLabel($status) }}</span></dd>
                                </dl>
                            </div>
                        </div>

                        <div class="card">
                            <div class="card-header">
                                <h4>{{ __('flinkiso_catalog.fields') }}</h4>
                            </div>
                            <div class="card-body">
                                @if (!empty($schemaFields))
                                    <dl class="row mb-0">
                                        @foreach ($schemaFields as $field)
                                            @php
                                                $fieldKey = (string) ($field['technical_key'] ?? '');
                                                $fieldValue = $rawValue($field);
                                            @endphp
                                            <dt class="col-sm-4 font-weight-bold">
                                                {{ $field['label'] ?? $fieldKey }}
                                                <small class="text-muted d-block"><bdi>{{ $fieldKey }}</bdi></small>
                                            </dt>
                                            <dd class="col-sm-8">
                                                @if (is_array($fieldValue) && $fieldValue !== [])
                                                    <pre class="mb-0 small bg-light p-2 rounded">{{ json_encode($fieldValue, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                                                @else
                                                    {{ $formatValue($field, $fieldValue) }}
                                                @endif
                                            </dd>
                                        @endforeach
                                    </dl>
                                @else
                                    <p class="text-muted mb-0">No catalog fields are available for this module.</p>
                                @endif
                            </div>
                        </div>

                        <div class="card">
                            <div class="card-header">
                                <h4>{{ __('iso_overlay.history') }}</h4>
                            </div>
                            <div class="card-body">
                                @if ($record->auditEntries->isEmpty())
                                    <p class="text-muted mb-0">No audit history recorded yet.</p>
                                @else
                                    <div class="table-responsive">
                                        <table class="table table-sm table-striped font-14">
                                            <thead>
                                            <tr>
                                                <th>When</th>
                                                <th>Actor</th>
                                                <th>Action</th>
                                                <th>Status transition</th>
                                                <th>Comment</th>
                                                <th>Metadata</th>
                                            </tr>
                                            </thead>
                                            <tbody>
                                            @foreach ($record->auditEntries as $entry)
                                                <tr>
                                                    <td class="text-nowrap">{{ $entry->created_at?->format('Y-m-d H:i:s') ?? '—' }}</td>
                                                    <td>{{ $entry->actor?->full_name ?? ($entry->user_id ?? '—') }}</td>
                                                    <td><span class="badge badge-light">{{ $entry->action }}</span></td>
                                                    <td class="text-nowrap">
                                                        {{ $entry->old_status ?? '—' }} &rarr; {{ $entry->new_status ?? '—' }}
                                                    </td>
                                                    <td>{{ $entry->comment ?: '—' }}</td>
                                                    <td>
                                                        @if (!empty($entry->metadata))
                                                            <code class="small">{{ json_encode($entry->metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</code>
                                                        @else
                                                            —
                                                        @endif
                                                    </td>
                                                </tr>
                                            @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                @endif
                            </div>
                        </div>
                    </div>

                    <div class="col-lg-4">
                        <div class="card">
                            <div class="card-header">
                                <h4>Workflow actions</h4>
                            </div>
                            <div class="card-body">
                                @if ($status === 'draft' && $canSubmit)
                                    <form method="POST" action="{{ route('flinkiso.records.submit', $record) }}" class="mb-3">
                                        @csrf
                                        <button type="submit" class="btn btn-primary btn-block">{{ __('public.submit') }}</button>
                                    </form>
                                @endif

                                @if ($status === 'submitted' && $canReview)
                                    <form method="POST" action="{{ route('flinkiso.records.review', $record) }}" class="mb-3">
                                        @csrf
                                        <div class="form-group">
                                            <label for="review-comment">{{ __('flinkiso_catalog.review_comment') }}</label>
                                            <textarea id="review-comment" name="comment" class="form-control" rows="2" maxlength="4000"></textarea>
                                        </div>
                                        <button type="submit" class="btn btn-primary btn-block">{{ __('public.review') }}</button>
                                    </form>
                                @endif

                                @if ($status === 'reviewed' && $canApprove)
                                    @if ($isCreator && !$canOverrideSelfApproval)
                                        <p class="text-muted mb-3">
                                            You created this record. A different user must approve it, or your role needs the
                                            “Override self-approval” permission.
                                        </p>
                                    @else
                                        <form method="POST" action="{{ route('flinkiso.records.approve', $record) }}" class="mb-3">
                                            @csrf
                                            <div class="form-group">
                                                <label for="approve-comment">{{ __('flinkiso_catalog.review_comment') }}</label>
                                                <textarea id="approve-comment" name="comment" class="form-control" rows="2" maxlength="4000"></textarea>
                                            </div>
                                            <div class="form-group">
                                                <label for="approve-override">
                                                    Override reason
                                                    @if ($isCreator)<span class="text-danger">*</span>@endif
                                                </label>
                                                <input id="approve-override" type="text" name="override_reason" class="form-control" maxlength="4000" placeholder="Required when approving your own record" @if ($isCreator) required @endif>
                                                @if ($isCreator)
                                                    <small class="form-text text-muted">You are the creator; self-approval requires an override reason and is audited.</small>
                                                @endif
                                            </div>
                                            <button type="submit" class="btn btn-success btn-block">Approve</button>
                                        </form>
                                    @endif
                                @endif

                                @if ($status === 'approved' && $canPublish)
                                    <form method="POST" action="{{ route('flinkiso.records.publish', $record) }}" class="mb-3">
                                        @csrf
                                        <button type="submit" class="btn btn-success btn-block">{{ __('iso_overlay.publish') }}</button>
                                    </form>
                                @endif

                                @if ($status === 'published' && $canPublish)
                                    <form method="POST" action="{{ route('flinkiso.records.archive', $record) }}" class="mb-3">
                                        @csrf
                                        <button type="submit" class="btn btn-outline-danger btn-block">{{ __('iso_overlay.archive') }}</button>
                                    </form>
                                @endif

                                @if (in_array($status, ['submitted', 'reviewed', 'approved'], true) && $canReturn)
                                    <hr>
                                    <form method="POST" action="{{ route('flinkiso.records.return', $record) }}">
                                        @csrf
                                        <div class="form-group">
                                            <label for="return-comment">Return comment <span class="text-danger">*</span></label>
                                            <textarea id="return-comment" name="comment" class="form-control" rows="2" maxlength="4000" required></textarea>
                                        </div>
                                        <button type="submit" class="btn btn-warning btn-block">Return for revision</button>
                                    </form>
                                @endif

                                @if (!$hasWorkflowAction)
                                    <p class="text-muted mb-0">No workflow actions are available for your role at this status.</p>
                                @endif
                            </div>
                        </div>

                        <div class="card">
                            <div class="card-header">
                                <h4>{{ __('iso_overlay.versions') }}</h4>
                            </div>
                            <div class="card-body">
                                <p class="text-muted font-12">Published versions are immutable snapshots. Rolling back creates a new editable draft and never changes a published snapshot.</p>
                                <a href="{{ route('flinkiso.records.versions', $record) }}" class="btn btn-outline-primary btn-block">{{ __('flinkiso_catalog.version_history') }}</a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </div>
@endsection
