@extends('iso-catalog.admin.layouts.app')

@section('content')
    <section class="section">
        <div class="section-header"><h1>{{ __('flinkiso_catalog.create') }} — {{ __('flinkiso_catalog.publish') }}</h1></div>
        <div class="section-body">
            <div class="card"><div class="card-body">
                <form method="post" action="{{ route('iso-catalog.admin.versions.store') }}">
                    @csrf
                    <div class="form-group">
                        <label for="version-standard">{{ __('flinkiso_catalog.field_labels.standard_id') }}</label>
                        <select id="version-standard" name="standard_id" class="form-control" required>
                            <option value="">{{ __('flinkiso_catalog.choose') }}</option>
                            @foreach($standards as $standard)
                                <option value="{{ $standard->id }}" @selected((string) old('standard_id') === (string) $standard->id)>{{ $standard->code }} — {{ $standard->title }}</option>
                            @endforeach
                        </select>
                        @error('standard_id')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    </div>
                    <div class="form-group">
                        <label for="version-notes">{{ __('flinkiso_catalog.notes') }}</label>
                        <textarea id="version-notes" name="notes" class="form-control" rows="3">{{ old('notes') }}</textarea>
                        @error('notes')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    </div>
                    <button class="btn btn-primary" type="submit">{{ __('flinkiso_catalog.save') }}</button>
                    <a class="btn btn-light" href="{{ route('iso-catalog.admin.versions.index') }}">{{ __('flinkiso_catalog.cancel') }}</a>
                </form>
            </div></div>
        </div>
    </section>
@endsection
