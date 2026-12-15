@extends('layouts.email')

@section('title', 'Acceso a Comparativo de ventas - REVENT CALZADO S.A.S.')

@section('content')
    <x-email.access-link module="Comparativo de ventas" :url="$url" />
@endsection
