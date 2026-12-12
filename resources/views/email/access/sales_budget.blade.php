@extends('layouts.email')

@section('title', 'Acceso a Presupuesto de ventas - REVENT CALZADO S.A.S.')

@section('content')
    <x-email.access-link module="Presupuesto de ventas" :url="$url" />
@endsection
