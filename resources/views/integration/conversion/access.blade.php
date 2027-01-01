@extends('layouts.integration')

@section('title', 'Acceso a Conversión por hora')

@section('content')
    <x-integration.access-form
        title="Acceso a Conversión por hora"
        :action="route('siigo.conversion_send_access_link')"
        :hint="'Solo correos autorizados. El enlace dura 24 horas.'" />
@endsection
