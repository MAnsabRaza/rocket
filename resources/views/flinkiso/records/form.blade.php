@php
    $locale = app()->getLocale();
    $dir = in_array($locale, ['ar', 'ur'], true) ? 'rtl' : 'ltr';
    $isEdit = $record !== null;
    $moduleId = $isEdit ? $record->module_id : ($moduleId ?? request('module_id'));
    $standardId = $isEdit ? $record->standard_id : ($standardId ?? request('standard_id'));
    $editionId = $isEdit ? $record->edition_id : ($editionId ?? request('edition_id'));
    $formAction = $isEdit ? route('flinkiso.records.update', $record) : route('flinkiso.records.store');
    $formMethod = $isEdit ? 'PUT' : 'POST';
    $cancelUrl = $isEdit ? route('flinkiso.records.show', $record) : route('flinkiso.records.index');
@endphp

@extends('admin.layouts.app')

@section('content')
    <div class="flinkiso-records-admin" dir="{{ $dir }}">
        <section class="section">
            <div class="section-header d-flex justify-content-between align-items-center">
                <h1>
                    {{ $isEdit ? __('flinkiso_catalog.edit') : __('flinkiso_catalog.create') }} — ISO record
                    @if ($isEdit)
                        <small class="text-muted"><bdi>{{ $record->technical_key }}</bdi></small>
                    @endif
                </h1>
                <div class="section-header-button">
                    <a href="{{ $cancelUrl }}" class="btn btn-light">{{ __('flinkiso_catalog.back') }}</a>
                </div>
            </div>

            <div class="section-body">
                @include('flinkiso.records._messages')

                <div class="card">
                    <div class="card-header">
                        <h4>{{ $isEdit ? __('flinkiso_catalog.edit') : __('flinkiso_catalog.create') }}</h4>
                    </div>
                    <div class="card-body">
                        <x-flinkiso.dynamic-record-form
                            :module-id="$moduleId"
                            :edition-id="$editionId"
                            :record-id="$isEdit ? $record->id : null"
                            :standard-id="$standardId"
                            :technical-key="$isEdit ? $record->technical_key : null"
                            :action="$formAction"
                            :method="$formMethod"
                            :cancel-url="$cancelUrl"
                            :submit-label="__('flinkiso_catalog.save')"
                            :locale="$locale"
                        />
                    </div>
                </div>
            </div>
        </section>
    </div>
@endsection
