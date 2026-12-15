@extends('layouts.integration')

@section('title', 'Acceso a Comparativo de ventas')

@section('content')
    <x-integration.access-form
        title="Acceso a Comparativo de ventas"
        :action="route('siigo.sales_comparison_send_access_link')"
        :hint="'Solo correos autorizados. El enlace dura 24 horas.'" />
@endsection
