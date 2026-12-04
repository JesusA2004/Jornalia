<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Lista semanal de asistencia · {{ $header->legalName }}</title>
    <style>
        @page { margin: 21pt 29pt 18pt 29pt; }
        * { font-family: Helvetica, Arial, sans-serif; }
        body { margin: 0; color: #1d2a27; font-size: 9.5pt; line-height: 1.2; }
        .sheet { page-break-after: always; }
        .sheet.last { page-break-after: auto; }

        table.head { width: 100%; border-collapse: collapse; }
        table.head td { padding: 0; vertical-align: top; }
        .logo-lana { height: 39pt; }
        .logo-clock { height: 33pt; margin-left: 13pt; margin-top: 4pt; }
        .org { font-size: 11.6pt; font-weight: bold; color: #1d2a27; margin-top: 1pt; }
        .addr { font-size: 9.3pt; color: #33403d; margin-top: 2pt; line-height: 1.15; }
        .title { font-size: 10.6pt; font-weight: bold; color: #0d3e43; text-align: right; margin-top: 6pt; }
        .week { font-size: 9.3pt; color: #33403d; text-align: right; margin-top: 1pt; }
        .gold { height: 2pt; background: #af8b51; margin-top: 9pt; }

        table.who { border-collapse: collapse; margin-top: 7pt; }
        table.who td { padding: 0 21pt 0 0; font-size: 9.8pt; white-space: nowrap; }
        table.who b { font-weight: bold; }

        table.days { width: 100%; border-collapse: collapse; margin-top: 6.5pt; table-layout: fixed; }
        table.days th { background: #0d3e43; color: #fff; font-size: 7.6pt; font-weight: bold; text-align: left; padding: 4.3pt 4.4pt 3.6pt; border-right: 0.5pt solid #486e71; }
        table.days th.last { border-right: 0; }
        table.days td { font-size: 9.4pt; padding: 4.4pt 4.4pt 3.45pt; border-bottom: 0.6pt solid #dde1db; }
        table.days .r { text-align: right; }
        table.days tr.total td { background: #f6efe1; font-weight: bold; border-bottom: 0.6pt solid #dde1db; }

        .legend { margin-top: 11pt; background: #f4f6f3; border-radius: 4pt; padding: 7pt 7.5pt 7.5pt; font-size: 9.2pt; text-align: justify; line-height: 1.15; }

        table.signs { width: 100%; border-collapse: collapse; margin-top: 19.5pt; }
        table.signs td { padding: 0; vertical-align: top; text-align: center; }
        table.signs .line { border-top: 0.8pt solid #1d2a27; padding-top: 4pt; font-size: 9.3pt; }
        table.signs .who { font-size: 7.4pt; margin-top: 1.5pt; }

        table.foot { width: 100%; border-collapse: collapse; margin-top: 12.5pt; }
        table.foot td { padding: 0; font-size: 7.8pt; color: #66736f; }
    </style>
</head>
<body>
@foreach ($sheets as $i => $sheet)
    <div class="sheet {{ $loop->last ? 'last' : '' }}">
        <table class="head">
            <tr>
                <td style="width: 30.3%; white-space: nowrap">
                    @if ($logo)<img src="{{ $logo }}" class="logo-lana" alt="Mr. Lana">@endif
                    @if ($systemLogo)<img src="{{ $systemLogo }}" class="logo-clock" alt="Mr. Clock">@endif
                </td>
                <td style="width: 41.3%">
                    <div class="org">{{ mb_strtoupper($header->legalName) }}</div>
                    <div class="addr">RFC {{ $header->rfc ?? 'Sin capturar' }}@if ($header->fiscalAddress) · {{ $header->fiscalAddress }}@endif</div>
                </td>
                <td style="width: 28.4%">
                    <div class="title">LISTA SEMANAL DE ASISTENCIA</div>
                    <div class="week">{{ $sheet['week_label'] }}</div>
                </td>
            </tr>
        </table>
        <div class="gold"></div>

        <table class="who">
            <tr>
                <td><b>Núm.:</b> {{ $sheet['employee_number'] !== '' ? $sheet['employee_number'] : '—' }}</td>
                <td><b>Nombre:</b> {{ $sheet['employee_name'] }}</td>
                <td><b>Sucursal:</b> {{ $sheet['branch'] !== '' ? $sheet['branch'] : '—' }}</td>
                <td><b>Departamento:</b> {{ $sheet['department'] !== '' ? $sheet['department'] : '—' }}</td>
                <td><b>Puesto:</b> {{ $sheet['position'] !== '' ? $sheet['position'] : '—' }}</td>
            </tr>
        </table>

        <table class="days">
            <thead>
            <tr>
                <th style="width: 8.87%">DÍA</th>
                <th style="width: 10.4%">ENTRADA</th>
                <th style="width: 16.8%">SALIDA A COMER</th>
                <th style="width: 10.67%">REGRESO</th>
                <th style="width: 8.4%">SALIDA</th>
                <th style="width: 12.8%" class="r">TRABAJADO</th>
                <th style="width: 10.4%" class="r">RETARDO</th>
                <th style="width: 9.6%" class="r">T. EXTRA</th>
                <th style="width: 12.06%" class="last">INCIDENCIA</th>
            </tr>
            </thead>
            <tbody>
            @foreach ($sheet['days'] as $day)
                <tr>
                    <td>{{ $day['day_label'] }}</td>
                    <td>{{ $day['clock_in'] }}</td>
                    <td>{{ $day['meal_out'] }}</td>
                    <td>{{ $day['meal_back'] }}</td>
                    <td>{{ $day['clock_out'] }}</td>
                    <td class="r">{{ $day['worked_label'] }}</td>
                    <td class="r">{{ $day['late_minutes'] > 0 ? $day['late_minutes'].' min' : '—' }}</td>
                    <td class="r">{{ $day['extra_minutes'] > 0 ? \App\Domain\Reports\Support\ReportFormat::minutes($day['extra_minutes']) : '—' }}</td>
                    <td>{{ $day['incidence'] }}</td>
                </tr>
            @endforeach
            <tr class="total">
                <td colspan="5">TOTALES DE LA SEMANA · A laborar {{ $sheet['totals']['scheduled'] }}</td>
                <td class="r">{{ $sheet['totals']['worked'] }}</td>
                <td class="r">{{ $sheet['totals']['late'] }}</td>
                <td class="r">{{ $sheet['totals']['extra'] }}</td>
                <td>{{ $sheet['totals']['absences'] }}</td>
            </tr>
            </tbody>
        </table>

        <div class="legend">Reconozco que los registros de entrada, salida, descanso e incidencias contenidos en esta lista corresponden a mi jornada de trabajo de la semana indicada, conforme al registro electrónico de jornada de la empresa (art. 132, fr. XXXIV, LFT).</div>

        <table class="signs">
            <tr>
                <td style="width: 47%">
                    <div class="line">Firma del colaborador</div>
                    <div class="who">{{ $sheet['employee_name'] }}</div>
                </td>
                <td style="width: 6%"></td>
                <td style="width: 47%">
                    <div class="line">Firma del jefe inmediato</div>
                    <div class="who">{{ $sheet['boss'] !== '' ? $sheet['boss'] : 'Nombre y puesto' }}</div>
                </td>
            </tr>
        </table>

        <table class="foot">
            <tr>
                <td>Folio {{ $sheet['folio'] }} · sello de integridad {{ $sheet['short_seal'] }}</td>
                <td style="text-align: right">Generado por {{ $header->systemName }} · {{ $generatedAt }} · Página {{ $i + 1 }} de {{ count($sheets) }}</td>
            </tr>
        </table>
    </div>
@endforeach
@if ($sheets === [])
    <p style="padding: 40pt 0; text-align: center; color: #66736f">Sin colaboradores para los filtros seleccionados.</p>
@endif
</body>
</html>
