<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Seguimiento de cotizaciones</title>
</head>
<body style="margin:0;padding:0;background-color:#F7F7FA;font-family:Arial,Helvetica,sans-serif;color:#21172F;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#F7F7FA;padding:24px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:680px;background-color:#FFFFFF;border-radius:14px;overflow:hidden;border:1px solid #E6E3EC;">
                    <tr>
                        <td style="background-color:#21172F;padding:20px 24px;">
                            <p style="margin:0;font-size:12px;letter-spacing:2px;text-transform:uppercase;color:#C9C3D4;">
                                DTW · Seguimiento de cotizaciones
                            </p>
                            <h1 style="margin:6px 0 0;font-size:20px;color:#FFFFFF;">
                                {{ count($expired) }} vencida(s) · {{ count($stale) }} sin seguimiento
                            </h1>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:24px;">
                            <p style="margin:0 0 20px;font-size:14px;line-height:1.6;color:#3B3348;">
                                Propuestas que siguen en estado <strong>Enviado</strong> y necesitan una llamada:
                                cerrarlas, renovar la vigencia o descartarlas.
                                @if ($expiredTotal + $staleTotal > 0)
                                    Monto pendiente de decisión: ${{ number_format($expiredTotal + $staleTotal, 2) }}.
                                @endif
                            </p>

                            @php
                                $groups = [
                                    ['title' => 'Ya vencieron (valid_until pasada)', 'color' => '#B91C1C', 'rows' => $expired],
                                    ['title' => 'Más de '.$days.' día(s) sin movimiento', 'color' => '#B45309', 'rows' => $stale],
                                ];
                            @endphp

                            @foreach ($groups as $group)
                                @continue(empty($group['rows']))

                                <h2 style="margin:0 0 8px;font-size:14px;color:{{ $group['color'] }};text-transform:uppercase;letter-spacing:1px;">
                                    {{ $group['title'] }}
                                </h2>

                                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:12px;line-height:1.5;border-collapse:collapse;margin-bottom:16px;">
                                    <tr>
                                        <th align="left" style="padding:6px 8px;border-bottom:2px solid #E6E3EC;color:#6B6478;font-size:11px;text-transform:uppercase;letter-spacing:1px;">Código</th>
                                        <th align="left" style="padding:6px 8px;border-bottom:2px solid #E6E3EC;color:#6B6478;font-size:11px;text-transform:uppercase;letter-spacing:1px;">Cliente</th>
                                        <th align="left" style="padding:6px 8px;border-bottom:2px solid #E6E3EC;color:#6B6478;font-size:11px;text-transform:uppercase;letter-spacing:1px;">Responsable</th>
                                        <th align="left" style="padding:6px 8px;border-bottom:2px solid #E6E3EC;color:#6B6478;font-size:11px;text-transform:uppercase;letter-spacing:1px;">Enviada</th>
                                        <th align="left" style="padding:6px 8px;border-bottom:2px solid #E6E3EC;color:#6B6478;font-size:11px;text-transform:uppercase;letter-spacing:1px;">Vence</th>
                                        <th align="right" style="padding:6px 8px;border-bottom:2px solid #E6E3EC;color:#6B6478;font-size:11px;text-transform:uppercase;letter-spacing:1px;">Monto</th>
                                    </tr>
                                    @foreach ($group['rows'] as $row)
                                        <tr>
                                            <td style="padding:6px 8px;border-bottom:1px solid #EFECF3;white-space:nowrap;">{{ $row['code'] }}</td>
                                            <td style="padding:6px 8px;border-bottom:1px solid #EFECF3;">
                                                {{ $row['client'] }}
                                                <span style="display:block;color:#8A8395;font-size:11px;">{{ $row['title'] }}</span>
                                            </td>
                                            <td style="padding:6px 8px;border-bottom:1px solid #EFECF3;color:#6B6478;">{{ $row['owner'] }}</td>
                                            <td style="padding:6px 8px;border-bottom:1px solid #EFECF3;white-space:nowrap;">{{ $row['sent_at'] }}</td>
                                            <td style="padding:6px 8px;border-bottom:1px solid #EFECF3;white-space:nowrap;">{{ $row['valid_until'] }}</td>
                                            <td align="right" style="padding:6px 8px;border-bottom:1px solid #EFECF3;white-space:nowrap;">
                                                {{ $row['amount'] > 0 ? '$'.number_format($row['amount'], 2) : '—' }}
                                            </td>
                                        </tr>
                                    @endforeach
                                </table>
                            @endforeach

                            <p style="margin:8px 0 0;">
                                <a href="{{ config('app.url') }}/quotes"
                                   style="display:inline-block;background-color:#7952A5;color:#FFFFFF;text-decoration:none;font-size:14px;padding:12px 20px;border-radius:8px;">
                                    Revisar cotizaciones
                                </a>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <td style="background-color:#F7F7FA;padding:16px 24px;font-size:12px;color:#8A8395;">
                            Aviso automático del sistema DTW · {{ now()->format('d/m/Y H:i') }} ·
                            El estado de la cotización lo cambia una persona, no este correo.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
