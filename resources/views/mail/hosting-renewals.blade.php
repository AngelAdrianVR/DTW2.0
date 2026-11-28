<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Renovaciones de hosting</title>
</head>
<body style="margin:0;padding:0;background-color:#F7F7FA;font-family:Arial,Helvetica,sans-serif;color:#21172F;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#F7F7FA;padding:24px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:680px;background-color:#FFFFFF;border-radius:14px;overflow:hidden;border:1px solid #E6E3EC;">
                    <tr>
                        <td style="background-color:#21172F;padding:20px 24px;">
                            <p style="margin:0;font-size:12px;letter-spacing:2px;text-transform:uppercase;color:#C9C3D4;">
                                DTW · Renovaciones de hosting
                            </p>
                            <h1 style="margin:6px 0 0;font-size:20px;color:#FFFFFF;">
                                {{ count($overdue) }} vencido(s) · {{ count($upcoming) }} por vencer
                            </h1>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:24px;">
                            <p style="margin:0 0 20px;font-size:14px;line-height:1.6;color:#3B3348;">
                                Servicios de hosting internos que requieren una decisión:
                                cobrar la renovación o suspender el servicio.
                                @if ($overdueTotal + $upcomingTotal > 0)
                                    Monto en juego: ${{ number_format($overdueTotal + $upcomingTotal, 2) }}.
                                @endif
                            </p>

                            @php
                                $groups = [
                                    ['title' => 'Vencidos', 'color' => '#B91C1C', 'rows' => $overdue],
                                    ['title' => 'Por vencer en los próximos '.$days.' día(s)', 'color' => '#B45309', 'rows' => $upcoming],
                                ];
                            @endphp

                            @foreach ($groups as $group)
                                @continue(empty($group['rows']))

                                <h2 style="margin:0 0 8px;font-size:14px;color:{{ $group['color'] }};text-transform:uppercase;letter-spacing:1px;">
                                    {{ $group['title'] }}
                                </h2>

                                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:13px;line-height:1.5;border-collapse:collapse;margin-bottom:16px;">
                                    <tr>
                                        <th align="left" style="padding:6px 8px;border-bottom:2px solid #E6E3EC;color:#6B6478;font-size:11px;text-transform:uppercase;letter-spacing:1px;">Cliente</th>
                                        <th align="left" style="padding:6px 8px;border-bottom:2px solid #E6E3EC;color:#6B6478;font-size:11px;text-transform:uppercase;letter-spacing:1px;">Proveedor</th>
                                        <th align="left" style="padding:6px 8px;border-bottom:2px solid #E6E3EC;color:#6B6478;font-size:11px;text-transform:uppercase;letter-spacing:1px;">Vence</th>
                                        <th align="left" style="padding:6px 8px;border-bottom:2px solid #E6E3EC;color:#6B6478;font-size:11px;text-transform:uppercase;letter-spacing:1px;">Estado</th>
                                        <th align="right" style="padding:6px 8px;border-bottom:2px solid #E6E3EC;color:#6B6478;font-size:11px;text-transform:uppercase;letter-spacing:1px;">Monto</th>
                                    </tr>
                                    @foreach ($group['rows'] as $row)
                                        <tr>
                                            <td style="padding:6px 8px;border-bottom:1px solid #EFECF3;">{{ $row['client'] }}</td>
                                            <td style="padding:6px 8px;border-bottom:1px solid #EFECF3;color:#6B6478;">{{ $row['service_provider'] }}</td>
                                            <td style="padding:6px 8px;border-bottom:1px solid #EFECF3;white-space:nowrap;">{{ $row['date'] }}</td>
                                            <td style="padding:6px 8px;border-bottom:1px solid #EFECF3;">{{ $row['status_label'] }}</td>
                                            <td align="right" style="padding:6px 8px;border-bottom:1px solid #EFECF3;white-space:nowrap;">
                                                {{ $row['amount'] > 0 ? '$'.number_format($row['amount'], 2) : '—' }}
                                            </td>
                                        </tr>
                                    @endforeach
                                </table>
                            @endforeach

                            <p style="margin:8px 0 0;">
                                <a href="{{ config('app.url') }}/hosting-clients"
                                   style="display:inline-block;background-color:#7952A5;color:#FFFFFF;text-decoration:none;font-size:14px;padding:12px 20px;border-radius:8px;">
                                    Revisar hostings
                                </a>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <td style="background-color:#F7F7FA;padding:16px 24px;font-size:12px;color:#8A8395;">
                            Aviso automático del sistema DTW · {{ now()->format('d/m/Y H:i') }} ·
                            Este correo no cambia estados: suspender un servicio lo decide una persona.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
