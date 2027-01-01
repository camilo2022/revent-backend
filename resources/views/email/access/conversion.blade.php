@extends('layouts.email')

@section('title', 'Acceso a Conversión por hora - REVENT CALZADO S.A.S.')

@section('content')
    <x-email.access-link module="Conversión por hora" :url="$url" />
@endsection
