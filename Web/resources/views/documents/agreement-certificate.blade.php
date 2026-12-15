<!DOCTYPE html>
<html lang="es-MX">
<head>
<meta charset="utf-8">
<title>Convenio de registro electrónico</title>
<style>
    @page { size: letter; margin: 14mm 15mm 16mm 15mm; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: 'Geist', 'DejaVu Sans', Arial, sans-serif; font-size: 9.6pt; line-height: 1.45; color: #111418; }
    .page { page-break-after: always; }
    .page:last-child { page-break-after: auto; }
    table { border-collapse: collapse; width: 100%; }
    td { vertical-align: top; }
    .band { background: #0b0d10; color: #fff; border-radius: 6px; }
    .band td { padding: 10px 14px; vertical-align: middle; }
    .band img { height: 34px; }
    .band .t { font-size: 13pt; font-weight: bold; letter-spacing: .2px; }
    .band .s { font-size: 8pt; color: #9fe7ef; }
    .accent { height: 3px; background: #3acdde; margin: 6px 0 12px; border-radius: 2px; }
    .label { font-size: 7pt; text-transform: uppercase; letter-spacing: .6px; color: #5b6470; }
    .value { font-size: 9.6pt; font-weight: bold; }
    .cards td.card { border: 1px solid #d9dee4; border-radius: 6px; padding: 8px 10px; }
    .gap { width: 10px; }
    h2 { font-size: 11pt; margin: 14px 0 6px; }
    .doc { border-left: 3px solid #3acdde; padding: 2px 0 2px 10px; }
    .doc h1, .doc h2, .doc h3 { font-size: 10.5pt; margin: 8px 0 4px; }
    .doc p { margin: 0 0 6px; text-align: justify; }
    .doc ul, .doc ol { margin: 0 0 6px 16px; padding: 0; }
    .check { width: 15px; height: 15px; border: 1.6px solid #111418; display: inline-block; text-align: center; font-weight: bold; font-size: 10pt; line-height: 13px; vertical-align: middle; margin-right: 6px; }
    .check.on { background: #3acdde; border-color: #0b0d10; }
    .accept { border: 1px solid #d9dee4; border-radius: 6px; padding: 8px 10px; margin-top: 10px; }
    .sign td.box { border: 1px solid #d9dee4; border-radius: 6px; padding: 10px 12px; }
    .sign .e { width: 60%; }
    .sign .p { width: 40%; border: 1.4px dashed #111418; }
    .kv td { padding: 2px 0; }
    .kv td.k { width: 34%; color: #5b6470; font-size: 8pt; }
    .kv td.v { font-size: 8.6pt; }
    .mono { font-family: 'DejaVu Sans Mono', 'Courier New', monospace; font-size: 7.2pt; word-break: break-all; }
    .line { border-bottom: 1px solid #111418; height: 34px; margin-bottom: 4px; }
    .muted { color: #5b6470; font-size: 7.6pt; }
    .pill { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 7.6pt; font-weight: bold; }
    .pill.ok { background: #d8f6f9; color: #075763; }
    .pill.no { background: #f1f2f4; color: #3b4250; }
    .foot { margin-top: 12px; border-top: 1px solid #d9dee4; padding-top: 6px; }
</style>
</head>
<body>
@foreach ($items as $item)
    @php($sig = $item['signature'])
    <div class="page">
        <table class="band">
            <tr>
                <td style="width: 46%">
                    @if ($item['logo'])
                        <img src="{{ $item['logo'] }}" alt="Mr. Clock">
                    @else
                        <span class="t">Mr. Clock</span>
                    @endif
                </td>
                <td style="text-align: right">
                    <div class="t">Convenio de registro electrónico</div>
                    <div class="s">Uso del teléfono como registro de asistencia · LFT art. 132 fr. XXXIV</div>
                </td>
            </tr>
        </table>
        <div class="accent"></div>

        <table class="cards">
            <tr>
                <td class="card" style="width: 50%">
                    <div class="label">Empresa</div>
                    <div class="value">{{ $item['company']['legal_name'] }}</div>
                    @if ($item['company']['rfc'])<div>RFC {{ $item['company']['rfc'] }}</div>@endif
                    @if ($item['company']['address'])<div class="muted">{{ $item['company']['address'] }}</div>@endif
                </td>
                <td class="gap"></td>
                <td class="card">
                    <div class="label">Colaborador</div>
                    <div class="value">{{ $item['employee']['name'] }}</div>
                    <div>No. {{ $item['employee']['number'] }}@if ($item['employee']['position']) · {{ $item['employee']['position'] }}@endif</div>
                    @if ($item['employee']['branch'])<div class="muted">Sucursal {{ $item['employee']['branch'] }}</div>@endif
                </td>
            </tr>
        </table>

        <h2>{{ $item['document']['title'] }} <span class="muted">· versión {{ $item['document']['version'] }}@if ($item['document']['published_at']) · publicada el {{ $item['document']['published_at'] }}@endif</span></h2>
        <div class="doc">{!! $item['document']['html'] !!}</div>

        <div class="accept">
            <span class="check {{ $sig ? 'on' : '' }}">{{ $sig ? '✓' : '' }}</span>
            <strong>Acepto</strong> usar mi teléfono como registro de mi asistencia en los términos de este convenio.
            @if ($sig)
                <span class="pill ok">Aceptado en la app</span>
            @elseif ($item['employee']['kiosk_only'])
                <span class="pill no">No aceptado · registra en kiosco</span>
            @else
                <span class="pill no">Pendiente de firma</span>
            @endif
        </div>

        <h2>Firmas</h2>
        <table class="sign">
            <tr>
                <td class="box e">
                    <div class="label">Firma electrónica</div>
                    @if ($sig)
                        <table class="kv">
                            <tr><td class="k">Fecha y hora</td><td class="v">{{ $sig['signed_at'] }} ({{ $sig['timezone'] }})</td></tr>
                            <tr><td class="k">Método</td><td class="v">{{ $sig['method'] }}</td></tr>
                            @if ($sig['device'])<tr><td class="k">Dispositivo</td><td class="v">{{ $sig['device'] }}</td></tr>@endif
                            @if ($sig['ip'])<tr><td class="k">IP</td><td class="v">{{ $sig['ip'] }}</td></tr>@endif
                            <tr><td class="k">Folio</td><td class="v mono">{{ $sig['folio'] }}</td></tr>
                            <tr><td class="k">Declaración</td><td class="v">{{ $sig['statement'] }}</td></tr>
                            <tr><td class="k">Huella del contenido</td><td class="v mono">{{ $sig['payload_sha256'] }}</td></tr>
                            <tr><td class="k">Sello de integridad</td><td class="v mono">{{ $sig['hash'] }}</td></tr>
                            @if ($sig['ack_hash'])<tr><td class="k">Acuse</td><td class="v mono">{{ $sig['ack_hash'] }}</td></tr>@endif
                        </table>
                    @else
                        <p class="muted">Sin firma electrónica. Firma autógrafa en el recuadro de la derecha y entrega a RH para adjuntarlo al expediente.</p>
                    @endif
                </td>
                <td class="gap"></td>
                <td class="box p">
                    <div class="label">Firma autógrafa (respaldo)</div>
                    <div style="height: 26px"></div>
                    <div class="line"></div>
                    <div class="muted">Nombre</div>
                    <div style="height: 18px"></div>
                    <div class="line" style="height: 52px"></div>
                    <div class="muted">Firma</div>
                    <div style="height: 14px"></div>
                    <div class="line" style="height: 22px"></div>
                    <div class="muted">Fecha</div>
                </td>
            </tr>
        </table>

        <div class="foot muted">
            Documento SHA-256 <span class="mono">{{ $item['document']['sha256'] }}</span><br>
            Generado el {{ $item['generated_at'] }} por Mr. Clock. La firma electrónica es un registro inmutable y encadenado; esta constancia sólo la reproduce.
        </div>
    </div>
@endforeach
</body>
</html>
