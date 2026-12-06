@php
    $dir = in_array(app()->getLocale(), ['ar', 'ur'], true) ? 'rtl' : 'ltr';
@endphp

@extends('admin.layouts.app')

@section('content')
    <div class="iso-catalog-admin" dir="{{ $dir }}">
        @if(session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif

        @if(isset($errors) && $errors->any())
            <div class="alert alert-danger">
                <ul class="mb-0">
                    @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
                </ul>
            </div>
        @endif

        {{-- No inner catalog sidebar: the global admin sidebar already exposes ISO Catalog. --}}
        @yield('content')
    </div>
@endsection
