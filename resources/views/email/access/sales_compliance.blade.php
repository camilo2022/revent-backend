@extends('layouts.email')

@section('title', 'Acceso a Cumplimiento de ventas - REVENT CALZADO S.A.S.')

@section('content')
    <x-email.access-link module="Cumplimiento de ventas" :url="$url" />
@endsection
