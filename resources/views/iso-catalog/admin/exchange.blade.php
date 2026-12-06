@extends('iso-catalog.admin.layouts.app')

@section('content')
    <section class="section">
        <div class="section-header"><h1>{{ __('flinkiso_catalog.import') }} / {{ __('flinkiso_catalog.export_json') }}</h1></div>
        <div class="section-body">
            <div class="row">
                <div class="col-lg-6">
                    <div class="card"><div class="card-body">
                        <h5>{{ __('flinkiso_catalog.export_csv') }}</h5>
                        <p class="text-muted">JSON bundle: standards, editions, clauses, modules, field groups, fields, lookups, validation rules, dependencies.</p>
                        <a class="btn btn-primary" href="{{ route('iso-catalog.admin.export') }}">{{ __('flinkiso_catalog.export_csv') }}</a>
                        <dl class="row mt-3 mb-0">
                            @foreach($summary as $key => $count)
                                <dt class="col-sm-7">{{ ucwords(str_replace('_', ' ', $key)) }}</dt><dd class="col-sm-5">{{ $count }}</dd>
                            @endforeach
                        </dl>
                    </div></div>
                </div>
                <div class="col-lg-6">
                    <div class="card"><div class="card-body">
                        <h5>{{ __('flinkiso_catalog.import') }}</h5>
                        <form method="post" action="{{ route('iso-catalog.admin.import') }}" enctype="multipart/form-data">
                            @csrf
                            <div class="form-group">
                                <label for="catalog-import-file">{{ __('flinkiso_catalog.import_file') }}</label>
                                <input id="catalog-import-file" class="form-control-file" type="file" name="file" accept=".json,application/json">
                            </div>
                            <div class="form-group">
                                <label for="catalog-import-json">JSON</label>
                                <textarea id="catalog-import-json" class="form-control" name="json_content" rows="8" placeholder='{"format":"flinkiso-catalog-definitions","standards":[]}'></textarea>
                            </div>
                            <button class="btn btn-secondary" type="submit" onclick="return confirm('{{ __('flinkiso_catalog.confirm') }}')">{{ __('flinkiso_catalog.import') }}</button>
                        </form>
                    </div></div>
                </div>
            </div>
        </div>
    </section>
@endsection
