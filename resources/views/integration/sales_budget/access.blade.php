@extends('layouts.integration')

@section('title', 'Acceso a Presupuesto de ventas')

@section('content')
    <x-integration.access-form
        title="Acceso a Presupuesto de ventas"
        :action="route('siigo.sales_budget_send_access_link')"
        hint="Solo los correos autorizados pueden solicitar acceso. El enlace dura 24 horas." />
@endsection
