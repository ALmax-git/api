@extends('layouts.app')

@section('content')
    <livewire:licenses.activate-license :license="$license" />
@endsection