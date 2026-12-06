@extends('iso-catalog.admin.layouts.app')

@section('content')
    <section class="section">
        <div class="section-header d-flex justify-content-between align-items-center">
            <h1>{{ $record->standard?->code }} — v{{ $record->version_no }}</h1>
            <a class="btn btn-light" href="{{ route('iso-catalog.admin.versions.index') }}">{{ __('flinkiso_catalog.back') }}</a>
        </div>
        <div class="section-body">
            <div class="card mb-3"><div class="card-body">
                <dl class="row mb-0">
                    <dt class="col-sm-3">{{ __('flinkiso_catalog.field_labels.status') }}</dt><dd class="col-sm-9"><span class="badge badge-info">{{ $record->status }}</span></dd>
                    <dt class="col-sm-3">{{ __('flinkiso_catalog.field_labels.standard_id') }}</dt><dd class="col-sm-9">{{ $record->standard?->code }} — {{ $record->standard?->title }}</dd>
                    <dt class="col-sm-3">{{ __('flinkiso_catalog.field_labels.version') }}</dt><dd class="col-sm-9">{{ $record->version_no }}</dd>
                    <dt class="col-sm-3">{{ __('flinkiso_catalog.notes') }}</dt><dd class="col-sm-9"><code>{{ $record->content_hash ?: '—' }}</code></dd>
                    <dt class="col-sm-3">{{ __('flinkiso_catalog.published') }}</dt><dd class="col-sm-9">{{ $record->published_at ?: '—' }}</dd>
                </dl>
            </div></div>

            <div class="row">
                <div class="col-lg-6">
                    @can('admin_iso_catalog_publish')
                        @if(in_array($record->status, ['draft', 'returned'], true))
                            <div class="card mb-3"><div class="card-body">
                                <h5>{{ __('flinkiso_catalog.publish') }}</h5>
                                <form method="post" action="{{ route('iso-catalog.admin.versions.publish', $record->id) }}">
                                    @csrf
                                    <div class="form-group">
                                        <label for="confirmed-by">{{ __('flinkiso_catalog.second_approver') }}</label>
                                        <select id="confirmed-by" name="confirmed_by" class="form-control" required>
                                            <option value="">{{ __('flinkiso_catalog.choose') }}</option>
                                            @foreach($users as $user)
                                                @continue((int) $user->id === (int) auth()->id())
                                                <option value="{{ $user->id }}">{{ $user->full_name ?: $user->email }} #{{ $user->id }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="form-group">
                                        <label for="publish-note">{{ __('flinkiso_catalog.notes') }}</label>
                                        <textarea id="publish-note" name="note" class="form-control" rows="2"></textarea>
                                    </div>
                                    <button class="btn btn-success" type="submit" onclick="return confirm('{{ __('flinkiso_catalog.confirm') }}')">{{ __('flinkiso_catalog.publish') }}</button>
                                </form>
                            </div></div>
                        @elseif($record->status === 'published')
                            <div class="card mb-3"><div class="card-body">
                                <h5>{{ __('flinkiso_catalog.retire') }}</h5>
                                <form method="post" action="{{ route('iso-catalog.admin.versions.retire', $record->id) }}">
                                    @csrf
                                    <div class="form-group">
                                        <label for="retire-reason">{{ __('flinkiso_catalog.notes') }}</label>
                                        <textarea id="retire-reason" name="reason" class="form-control" rows="2"></textarea>
                                    </div>
                                    <button class="btn btn-outline-danger" type="submit" onclick="return confirm('{{ __('flinkiso_catalog.confirm') }}')">{{ __('flinkiso_catalog.retire') }}</button>
                                </form>
                            </div></div>
                        @endif
                    @endcan

                    @can('admin_iso_catalog_review')
                        <div class="card mb-3"><div class="card-body">
                            <h5>{{ __('flinkiso_catalog.actions') }}</h5>
                            <form method="post" action="{{ route('iso-catalog.admin.versions.comments.store', $record->id) }}">
                                @csrf
                                <div class="form-group">
                                    <label for="review-comment">{{ __('flinkiso_catalog.notes') }}</label>
                                    <textarea id="review-comment" name="comment" class="form-control" rows="3" required></textarea>
                                </div>
                                <button class="btn btn-secondary" type="submit">{{ __('flinkiso_catalog.save') }}</button>
                            </form>
                            @if(in_array($record->status, ['draft', 'returned'], true))
                                <form class="mt-2" method="post" action="{{ route('iso-catalog.admin.versions.return', $record->id) }}">
                                    @csrf
                                    <div class="form-group">
                                        <label for="return-comment">{{ __('flinkiso_catalog.notes') }}</label>
                                        <textarea id="return-comment" name="comment" class="form-control" rows="2" required></textarea>
                                    </div>
                                    <button class="btn btn-outline-warning" type="submit">{{ __('flinkiso_catalog.cancel') }}</button>
                                </form>
                            @endif
                        </div></div>
                    @endcan
                </div>

                <div class="col-lg-6">
                    <div class="card"><div class="card-body">
                        <h5>{{ __('flinkiso_catalog.notes') }}</h5>
                        @forelse($record->comments as $comment)
                            <div class="border-bottom py-2">
                                <div><strong>{{ $comment->user?->full_name ?: ('#' . $comment->user_id) }}</strong>
                                    <span class="badge badge-light">{{ $comment->action }}</span>
                                    <small class="text-muted">{{ $comment->created_at }}</small></div>
                                <div>{{ $comment->comment }}</div>
                            </div>
                        @empty
                            <p class="text-muted mb-0">{{ __('flinkiso_catalog.no_rows') }}</p>
                        @endforelse
                    </div></div>
                </div>
            </div>
        </div>
    </section>
@endsection
