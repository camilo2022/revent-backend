@extends('layouts.email')

@section('title', 'Cumplimiento de ventas')

@section('content')
    @php
        $money = fn ($n) => '$' . number_format((float) $n, 0, ',', '.');
        $pct = fn ($n) => $n === null ? '—' : rtrim(rtrim(number_format($n, 1, ',', '.'), '0'), ',') . '%';
        $total = $day['total'];
        $running = collect($day['cuts'])->firstWhere('state', 'en curso');
        $expected = $running['expected'] ?? 100;
        $ranked = collect($day['stores'])->filter(fn ($s) => $s['percent'] !== null)->sortByDesc('percent')->values();
        $font = 'font-family:Segoe UI, Arial, sans-serif;';
    @endphp

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f3f4f6;">
        <tr>
            <td align="center" style="padding:24px 12px;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:640px; width:100%;">
                    <tr>
                        <td style="background-color:#ffffff; border:1px solid #e5e7eb; border-radius:12px; padding:18px 20px; {{ $font }}">
                            <p style="margin:0 0 4px 0; font-size:16px; font-weight:bold; color:#111827;">
                                Cumplimiento del día: {{ $pct($total['percent']) }}
                            </p>
                            <p style="margin:0; font-size:13px; color:#4b5563; line-height:1.5;">
                                {{ ucfirst(\Carbon\Carbon::parse($day['date'])->locale('es')->isoFormat('dddd D [de] MMMM')) }}{{ $day['clock'] ? ' hasta las ' . $day['clock'] : '' }}.
                                Venta {{ $money($total['total']) }}@if ($total['budget_now'] && $day['is_today']) de {{ $money($total['budget_now']) }} que debían llevar a esta hora ({{ $pct($expected) }} del día)@elseif ($total['budget']) de un presupuesto de {{ $money($total['budget']) }}@endif.
                                @if ($total['difference'] !== null)
                                    <strong style="color:{{ $total['difference'] >= 0 ? '#15803d' : '#b91c1c' }};">{{ $total['difference'] >= 0 ? 'Van por encima ' : 'Faltan ' }}{{ $money(abs($total['difference'])) }}.</strong>
                                @endif
                            </p>
                            <p style="margin:8px 0 0 0; font-size:13px; color:#4b5563; line-height:1.5;">
                                {{ $day['last_week']['is_week_ago'] ? 'La semana pasada' : 'El día de comparación' }}{{ $day['is_today'] ? ' a esta hora' : ', el día completo' }}: {{ $money($day['last_week']['total']) }}
                                ({{ $day['last_week']['difference'] >= 0 ? '+' : '−' }}{{ $money(abs($day['last_week']['difference'])) }}).
                                {{ number_format($total['invoices'], 0, ',', '.') }} facturas, ticket promedio {{ $total['ticket'] ? $money($total['ticket']) : '—' }}.
                            </p>
                        </td>
                    </tr>

                    @if ($ranked->isNotEmpty())
                        <tr><td height="12"></td></tr>
                        <tr>
                            <td style="background-color:#ffffff; border:1px solid #e5e7eb; border-radius:12px; padding:14px 20px; {{ $font }}">
                                <p style="margin:0 0 6px 0; font-size:13px; font-weight:bold; color:#15803d;">Van mejor</p>
                                @foreach ($ranked->take(3) as $store)
                                    <p style="margin:0; font-size:13px; color:#374151;">{{ $store['name'] }}: <strong>{{ $pct($store['percent']) }}</strong> ({{ $money($store['total']) }})</p>
                                @endforeach
                                <p style="margin:12px 0 6px 0; font-size:13px; font-weight:bold; color:#b91c1c;">Necesitan apoyo</p>
                                @foreach ($ranked->reverse()->take(3) as $store)
                                    <p style="margin:0; font-size:13px; color:#374151;">{{ $store['name'] }}: <strong>{{ $pct($store['percent']) }}</strong>@if ($store['difference'] !== null && $store['difference'] < 0), les faltan {{ $money(abs($store['difference'])) }}@endif</p>
                                @endforeach
                            </td>
                        </tr>
                    @endif

                    <tr><td height="12"></td></tr>
                    <tr>
                        <td style="{{ $font }} font-size:12px; color:#6b7280; line-height:1.5;">
                            La imagen adjunta es el tablero completo de todas las tiendas, como la de "Crear imagen".
                            <a href="{{ $url }}" style="color:#1d4ed8; font-weight:600;">Abrir el tablero</a> (el enlace sirve hasta hoy a medianoche).
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
@endsection
