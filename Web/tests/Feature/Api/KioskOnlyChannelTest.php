<?php

use App\Domain\Signatures\PunchDocumentsGate;
use App\Models\ComplianceAlert;
use App\Models\Employee;
use App\Models\Punch;
use Tests\Feature\Api\Concerns\MobileApi;

uses(MobileApi::class);

/*
| Colaborador «sólo kiosco» (no aceptó usar su teléfono): la app no le deja marcar
| en línea; sin conexión se registra y RH recibe la alerta `punch_outside_kiosk`.
*/

beforeEach(function () {
    $this->setUpMobile();
    $this->emp->forceFill(['attendance_channel' => Employee::CHANNEL_KIOSK])->save();
});

it('rechaza el marcaje en línea desde la app con kiosk_only', function () {
    $response = $this->mobile('POST', '/attendance/punches', $this->signedPunch('clock_in', $this->challenge()));

    $this->assertApiError($response, 403, 'kiosk_only');
    expect(Punch::query()->where('employee_id', $this->emp->id)->count())->toBe(0);
});

it('registra el marcaje sin conexión desde la app y alerta a RH', function () {
    $offline = $this->signedPunch('clock_in', null, ['device_time' => now()->subMinutes(30)->utc()->format('Y-m-d\TH:i:s.v\Z')]);

    $results = $this->mobile('POST', '/sync/punches', ['punches' => [$offline]])->assertOk()->json('data.results');

    expect($results[0]['result'])->toBe('created')
        ->and(ComplianceAlert::query()->where('employee_id', $this->emp->id)->where('rule_code', PunchDocumentsGate::RULE_PUNCH_OUTSIDE_KIOSK)->exists())->toBeTrue();
});
