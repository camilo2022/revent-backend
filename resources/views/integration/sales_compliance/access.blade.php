@extends('layouts.integration')

@section('title', 'Acceso a Cumplimiento de ventas')

@section('content')
    <x-integration.access-form
        title="Acceso a Cumplimiento de ventas"
        :action="route('siigo.sales_compliance_send_access_link')"
        :hint="'Solo correos @' . config('siigo.mail.domain') . '. El enlace dura 24 horas.'" />
@endsection
