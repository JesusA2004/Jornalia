<?php

use App\Domain\Security\PermissionCatalog;
use App\Domain\Signatures\AgreementCertificate;
use App\Domain\Signatures\Pdf\DesignedPdf;
use App\Domain\Signatures\RegistrationDocuments;
use App\Domain\Signatures\SignaturePinService;
use App\Models\AuditLog;
use App\Models\ElectronicSignature;
use App\Models\Employee;
use App\Models\PolicyDocument;
use App\Models\User;
use Tests\Concerns\BuildsWorkforce;

uses(BuildsWorkforce::class);

/*
| Constancia PDF del convenio de registro (Browsershot con respaldo Dompdf) y
| canal «sólo kiosco» para quien no acepta usar su teléfono.
*/

beforeEach(function () {
    $this->seedLegal();
    $this->org = $this->organization();
    $this->hr = $this->userIn($this->org, PermissionCatalog::ROLE_HR_ADMIN, allBranches: true);
    $this->employee = $this->employee($this->org);
    $body = "# Convenio\n\nEl colaborador acepta usar su teléfono como registro de asistencia.";
    $this->doc = PolicyDocument::query()->create([
        'code' => RegistrationDocuments::AGREEMENT, 'title' => 'Convenio de registro electrónico', 'version' => '1.0',
        'body_markdown' => $body, 'sha256' => hash('sha256', $body), 'requires_acknowledgement' => true, 'published_at' => now()->subMinute(),
    ]);
    config(['pdf.engine' => 'dompdf']);
});

function signAgreement($test): ElectronicSignature
{
    /** @var User $user */
    $user = $test->employee->user;
    app(SignaturePinService::class)->set($user, '4826');

    return app(RegistrationDocuments::class)->sign($user, $test->employee, $test->doc, ElectronicSignature::METHOD_PIN, '4826', null);
}

it('genera la constancia firmada con datos de firma y espacio de firma autógrafa', function () {
    $signature = signAgreement($this);
    $data = app(AgreementCertificate::class)->data($this->employee);
    $html = app(AgreementCertificate::class)->html([$data]);

    expect($data['signature']['hash'])->toBe($signature->hash)
        ->and($html)->toContain('Firma autógrafa')->toContain('Nombre')->toContain($signature->uuid)
        ->toContain('Acepto')->toContain('El colaborador acepta usar su teléfono');
});

it('RH descarga la constancia en PDF con el respaldo Dompdf', function () {
    signAgreement($this);

    $response = $this->actingAs($this->hr)->get("/colaboradores/{$this->employee->id}/convenio/constancia")->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and(str_starts_with((string) $response->getContent(), '%PDF'))->toBeTrue()
        ->and(AuditLog::query()->where('action', 'employee.agreement_certificate')->exists())->toBeTrue();
});

it('si Browsershot no está disponible usa Dompdf sin fallar', function () {
    config(['pdf.engine' => 'browsershot', 'pdf.browsershot.chrome_path' => 'Z:/no-existe/chrome.exe', 'pdf.browsershot.node_binary' => 'Z:/no-existe/node.exe', 'pdf.browsershot.timeout' => 10]);
    $pdf = app(DesignedPdf::class);

    $out = $pdf->render('<html><body><p>Prueba</p></body></html>');

    expect(str_starts_with($out, '%PDF'))->toBeTrue()->and($pdf->lastEngine)->toBe(DesignedPdf::ENGINE_DOMPDF);
});

it('descarga por lote una constancia por colaborador', function () {
    signAgreement($this);
    $this->employee($this->org);

    $response = $this->actingAs($this->hr)->get('/colaboradores/convenios/constancias')->assertOk();
    expect(str_starts_with((string) $response->getContent(), '%PDF'))->toBeTrue();
});

it('RH marca «Usa kiosco» con motivo y queda auditado; firmar el convenio lo quita', function () {
    $this->actingAs($this->hr)->post("/colaboradores/{$this->employee->id}/canal", ['channel' => 'kiosk', 'reason' => 'No aceptó usar su teléfono'])
        ->assertSessionHasNoErrors();

    $employee = $this->employee->fresh();
    expect($employee->usesKioskOnly())->toBeTrue()
        ->and(AuditLog::query()->where('action', 'employee.channel_kiosk')->exists())->toBeTrue();

    $this->employee = $employee;
    signAgreement($this);
    expect($employee->fresh()->usesKioskOnly())->toBeFalse();
});

it('el colaborador rechaza el convenio desde la app y queda sólo kiosco', function () {
    $user = $this->employee->user;
    $token = $user->createToken('device:test', ['mobile'], now()->addDay())->plainTextToken;

    $this->withToken($token)->postJson("/api/v1/documents/{$this->doc->id}/decline", ['reason' => 'Prefiero el kiosco'])
        ->assertOk()->assertJsonPath('data.attendance_channel', Employee::CHANNEL_KIOSK);

    expect($this->employee->fresh()->usesKioskOnly())->toBeTrue();
});
