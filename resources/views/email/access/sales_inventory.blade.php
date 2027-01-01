@extends('layouts.email')

@section('title', 'Acceso a Ventas contra inventario - REVENT CALZADO S.A.S.')

@section('content')
    <x-email.access-link module="Ventas contra inventario" :url="$url" />
@endsection
