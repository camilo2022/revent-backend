@extends('layouts.email')

@section('title', 'Acceso a Traslados por recepcionar - REVENT CALZADO S.A.S.')

@section('content')
    <x-email.access-link module="Traslados por recepcionar" :url="$url" />
@endsection
