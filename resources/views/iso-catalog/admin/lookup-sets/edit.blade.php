@extends('iso-catalog.admin.layouts.app')
@section('content')
    @include('iso-catalog.admin.partials.form', ['definition' => $definition, 'record' => $record, 'defaults' => $defaults])
@endsection
