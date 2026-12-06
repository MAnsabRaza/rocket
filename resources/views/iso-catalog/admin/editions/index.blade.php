@extends('iso-catalog.admin.layouts.app')
@section('content')
    @include('iso-catalog.admin.partials.index', ['definition' => $definition, 'rows' => $rows, 'search' => $search])
@endsection
