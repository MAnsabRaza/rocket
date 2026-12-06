@extends('iso-catalog.admin.layouts.app')
@section('content')
    @include('iso-catalog.admin.partials.show', ['definition' => $definition, 'record' => $record])
@endsection
