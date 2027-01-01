@extends('layouts.integration')

@section('title', 'Acceso a Traslados por recepcionar')

@section('content')
    <x-integration.access-form
        title="Acceso a Traslados por recepcionar"
        :action="route('siigo.pending_transfers_send_access_link')"
        :hint="'Solo correos autorizados. El enlace dura 24 horas.'" />
@endsection
