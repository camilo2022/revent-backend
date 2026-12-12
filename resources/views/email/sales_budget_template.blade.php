@extends('layouts.email')

@section('title', 'Plantilla de presupuesto de ventas - REVENT CALZADO S.A.S.')

@section('content')
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f3f4f6;">
    <tr>
        <td align="center" style="padding:24px 12px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:520px; width:100%;">
                <tr>
                    <td style="background-color:#111827; border-radius:12px; padding:26px 24px; font-family:Segoe UI, Arial, sans-serif;">
                        <p style="margin:0 0 4px 0; font-size:11px; font-weight:bold; color:#9ca3af;">REVENT CALZADO S.A.S.</p>
                        <p style="margin:0; font-size:19px; font-weight:bold; color:#ffffff; line-height:1.3;">Presupuesto de ventas {{ $month }}</p>
                    </td>
                </tr>
                <tr><td style="height:16px; line-height:16px; font-size:0;">&nbsp;</td></tr>
                <tr>
                    <td style="background-color:#ffffff; border:1px solid #eef0f2; border-radius:12px; padding:24px; font-family:Segoe UI, Arial, sans-serif; font-size:14px; color:#374151; line-height:1.6;">
                        @if ($ready)
                            <p style="margin:0 0 14px 0;">Ya está lista la plantilla de <strong>{{ $store ?? 'todas las tiendas' }}</strong>, con las ventas de {{ $baseMonth }}. Va adjunta en este correo.</p>
                            <p style="margin:0;">Ábrela, dale "Habilitar edición", llena las columnas amarillas y súbela en el módulo Presupuesto de ventas.</p>
                        @else
                            <p style="margin:0;">No se pudieron traer de Siigo las ventas de {{ $baseMonth }}. Vuelve a pedir la plantilla en unos minutos desde el módulo Presupuesto de ventas.</p>
                        @endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
@endsection
