@extends('layouts.integration')

@section('title', 'Acceso a Ventas contra inventario')

@section('content')
    <x-integration.access-form
        title="Acceso a Ventas contra inventario"
        :action="route('siigo.sales_inventory_send_access_link')"
        :hint="'Solo correos autorizados. El enlace dura 24 horas.'" />
@endsection
