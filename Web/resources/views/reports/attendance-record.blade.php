<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Registro de asistencia · {{ $header->legalName }}</title>
    <style>
        @page { margin: 27pt 29pt 44pt 29pt; }
        * { font-family: "DejaVu Sans", sans-serif; }
        body { margin: 0; color: #000; font-size: 6.6pt; line-height: 1.18; }
        .record { page-break-after: always; }
        .record.last { page-break-after: auto; }

        table.head { width: 100%; border-collapse: collapse; }
        table.head td { padding: 0; vertical-align: middle; }
        .logo { height: 24pt; }
        .org { font-size: 7.6pt; font-weight: bold; }
        .addr { font-size: 6.4pt; margin-top: 1.5pt; }
        table.band { width: 100%; border-collapse: collapse; margin-top: 3pt; border-bottom: 0.7pt solid #000; }
        table.band td { padding: 0 0 1.2pt; font-size: 6.4pt; }
        .who { text-align: center; font-size: 10pt; font-weight: bold; margin-top: 2pt; }
        table.info { width: 100%; border-collapse: collapse; margin-top: 5pt; }
        table.info td { padding: 0 0 2.2pt; font-size: 6.6pt; vertical-align: top; }
        table.info .k { font-weight: bold; }

        table.days { width: 100%; border-collapse: collapse; margin-top: 7pt; table-layout: fixed; }
        table.days thead { display: table-header-group; }
        table.days th { font-size: 7pt; font-weight: bold; text-align: left; padding: 0 0 1.6pt; border-bottom: 0.7pt solid #000; }
        table.days td { padding: 0.9pt 0 0.9pt; vertical-align: top; white-space: nowrap; }
        table.days tr.p td { font-size: 6.3pt; }
        table.days tr.d td { font-size: 7pt; font-weight: bold; border-bottom: 0.7pt solid #000; padding-bottom: 1.2pt; }
        table.days .c { text-align: center; }
        table.days .r { text-align: right; }

        table.total { width: 100%; border-collapse: collapse; margin-top: 12pt; page-break-inside: avoid; }
        table.total td { padding: 0; font-size: 10pt; font-weight: bold; }
        table.summary { width: 100%; border-collapse: collapse; margin-top: 9pt; }
        table.summary td { padding: 0 0 2.5pt; font-size: 6.5pt; }

        .sign-space { height: 78pt; }
        .sign { position: absolute; left: 0; right: 0; bottom: 6pt; }
        .sign .line { width: 160pt; margin: 0 auto; border-top: 0.6pt solid #000; padding-top: 2pt; text-align: center; font-size: 6.2pt; }
        .sign .legend { margin-top: 7pt; font-size: 6.5pt; text-align: justify; line-height: 1.25; }
    </style>
</head>
<body>
@foreach ($records as $i => $record)
    <div class="record {{ $loop->last ? 'last' : '' }}" data-record="{{ $i }}">
        <table class="head">
            <tr>
                <td style="width: 82pt">
                    @if ($logo)<img src="{{ $logo }}" class="logo" alt="Mr. Clock">@endif
                </td>
                <td>
                    <div class="org">{{ mb_strtoupper($header->legalName) }}</div>
                    @if ($header->fiscalAddress)<div class="addr">{{ mb_strtoupper($header->fiscalAddress) }}</div>@endif
                </td>
            </tr>
        </table>
        <table class="band">
            <tr>
                <td>REGISTRO DE ASISTENCIA</td>
                <td style="text-align: right">{{ $range }}</td>
            </tr>
        </table>

        <div class="who">{{ $record['title'] }}</div>

        <table class="info">
            <tr>
                <td class="k" style="width: 22%">Sucursal:</td>
                <td style="width: 15%">{{ $record['branch'] }}</td>
                <td class="k" style="width: 13%">Departamento:</td>
                <td style="width: 23%">{{ $record['department'] }}</td>
                <td class="k" style="width: 8%">Puesto:</td>
                <td style="width: 19%">{{ $record['position'] }}</td>
            </tr>
            <tr>
                <td class="k">Subdepartamento:</td>
                <td colspan="5">{{ $record['subdepartment'] }}</td>
            </tr>
        </table>

        <table class="days">
            <thead>
            <tr>
                <th style="width: 19%">Fecha</th>
                <th style="width: 10.5%">Entrada</th>
                <th style="width: 15%">Salida</th>
                <th style="width: 12%" class="c">Tiempo</th>
                <th style="width: 19.5%" class="c">Saldo</th>
                <th style="width: 12%; padding-right: 12pt" class="r">Retardo</th>
                <th style="width: 12%"></th>
            </tr>
            </thead>
            <tbody>
            @foreach ($record['days'] as $day)
                @foreach ($day['pairs'] as $p => $pair)
                    <tr class="p">
                        <td>{{ $p === 0 ? $day['short'] : '' }}</td>
                        <td>{{ $pair[0] }}</td>
                        <td>{{ $pair[1] }}</td>
                        <td></td><td></td><td></td><td></td>
                    </tr>
                @endforeach
                <tr class="d">
                    <td colspan="2">{{ $day['long'] }}</td>
                    <td>{{ $day['status'] }}</td>
                    <td class="c">{{ $day['worked_label'] }}</td>
                    <td class="c">{{ $day['balance_label'] }}</td>
                    <td class="r" style="padding-right: 18pt">{{ $day['late_label'] }}</td>
                    <td class="r">{{ $day['early_label'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>

        <table class="total">
            <tr>
                <td>Tiempo total laborado:</td>
                <td style="text-align: right">{{ $record['totals']['worked'] }}&nbsp;&nbsp;[{{ $record['totals']['worked_decimal'] }}]</td>
            </tr>
        </table>
        <table class="summary">
            <tr>
                <td style="width: 18%">Faltas</td>
                <td style="width: 14%; text-align: right; padding-right: 8pt">{{ $record['totals']['absences'] }}</td>
                <td style="width: 23%; padding-left: 28pt">% asistencia</td>
                <td style="width: 13%; text-align: right">{{ $record['totals']['attendance'] }}</td>
                <td style="width: 18%; padding-left: 26pt">Saldo de tiempo</td>
                <td style="width: 14%; text-align: right">{{ $record['totals']['balance'] }}&nbsp;&nbsp;[{{ $record['totals']['balance_decimal'] }}]</td>
            </tr>
            <tr>
                <td>Retardos</td>
                <td style="text-align: right; padding-right: 8pt">{{ $record['totals']['lates'] }}</td>
                <td colspan="4"></td>
            </tr>
        </table>

        <div class="sign-space"></div>
        <div class="sign">
            <div class="line">Firma del empleado</div>
            <div class="legend">{{ $legend }}</div>
        </div>
    </div>
@endforeach
@if ($records === [])
    <p style="padding: 40pt 0; text-align: center">Sin colaboradores para los filtros seleccionados.</p>
@endif
</body>
</html>
