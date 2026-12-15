<?php

use App\Domain\Security\PermissionCatalog;
use App\Models\AttendancePolicy;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\ComplianceAlert;
use App\Models\Geofence;
use App\Models\Punch;
use App\Notifications\GeofenceAlertNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Concerns\MobileApi;

/*
| Cuatro marcajes por jornada (entrada → comida opcional → salida), geocerca sólo en
| entrada y salida (fuera: se acepta, se marca y se avisa a quien tiene
| `alerts.geofence` con alcance) y marcaje sin conexión sin verificación facial.
| Sucursal en 19.4326, -99.1332 con radio de 100 m.
*/

uses(MobileApi::class);

beforeEach(function () {
    $this->setUpMobile();
    $this->branch = Branch::query()->where('code', 'MATRIZ')->firstOrFail();
    Geofence::query()->create([
        'organization_id' => $this->org->id,
        'branch_id' => $this->branch->id,
        'name' => 'Matriz',
        'latitude' => 19.4326,
        'longitude' => -99.1332,
        'radius_meters' => 100,
        'active' => true,
    ]);
});

/** Ubicación a ~`$meters` al norte de la sucursal. */
function locationAt(int $meters): array
{
    return [
        'latitude' => 19.4326 + $meters / 111_320,
        'longitude' => -99.1332,
        'accuracy_meters' => 10,
        'captured_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
        'is_mocked' => false,
    ];
}

function onlinePunch(string $type, int $meters = 0): TestResponse
{
    $t = test();

    return $t->mobile('POST', '/attendance/punches', $t->signedPunch($type, $t->challenge(), ['location' => locationAt($meters)]));
}

it('permite entrada, salida a comida, regreso y salida; rechaza el 5.º marcaje', function () {
    onlinePunch('clock_in')->assertCreated()
        ->assertJsonPath('data.workday.allowed_types', ['break_start', 'clock_out']);
    $this->travel(4)->hours();
    onlinePunch('break_start')->assertCreated()->assertJsonPath('data.workday.allowed_types', ['break_end']);
    $this->travel(1)->hours();
    onlinePunch('break_end')->assertCreated()->assertJsonPath('data.workday.allowed_types', ['clock_out']);
    $this->travel(3)->hours();
    onlinePunch('clock_out')->assertCreated()
        ->assertJsonPath('data.workday.allowed_types', [])
        ->assertJsonPath('data.workday.next_expected', null);

    $this->travel(10)->minutes();
    $this->assertApiError(onlinePunch('clock_in'), 409, 'punch_limit_reached');
    expect(Punch::query()->where('employee_id', $this->emp->id)->count())->toBe(4);
});

it('la comida es opcional y no se permite una segunda comida', function () {
    onlinePunch('clock_in')->assertCreated();
    $this->travel(3)->hours();
    onlinePunch('break_start')->assertCreated();
    $this->travel(30)->minutes();
    onlinePunch('break_end')->assertCreated();
    $this->travel(1)->hours();
    $this->assertApiError(onlinePunch('break_start'), 409, 'punch_limit_reached');

    // Sin comida: entrada → salida directa en la jornada siguiente.
    $this->travel(3)->hours();
    onlinePunch('clock_out')->assertCreated();
    $this->travelTo(now()->addDay()->setTime(15, 0));
    $this->token = $this->tokenFor($this->user, $this->device);
    onlinePunch('clock_in')->assertCreated()->assertJsonPath('data.workday.allowed_types', ['break_start', 'clock_out']);
    $this->travel(8)->hours();
    onlinePunch('clock_out')->assertCreated()->assertJsonPath('data.punch.status', 'accepted');
});

it('desde la cola sin conexión el 5.º marcaje se rechaza con motivo y queda en auditoría', function () {
    $in = $this->signedPunch('clock_in', null, ['device_time' => '2026-11-17T15:00:00.000Z']);
    $out = $this->signedPunch('clock_out', null, ['device_time' => '2026-11-17T15:30:00.000Z']);
    $again = $this->signedPunch('clock_in', null, ['device_time' => '2026-11-17T15:45:00.000Z']);

    $results = $this->mobile('POST', '/sync/punches', ['punches' => [$in, $out, $again]])->assertOk()->json('data.results');

    expect(array_column($results, 'result'))->toBe(['created', 'created', 'rejected'])
        ->and($results[2]['error']['code'])->toBe('punch_limit_reached')
        ->and($results[2]['error']['legacy_code'])->toBe('invalid_sequence')
        ->and($results[2]['error']['message'])->toContain('4 marcajes')
        ->and(AuditLog::query()->where('action', 'punch.rejected_limit')->where('context->client_uuid', $again['client_uuid'])->exists())->toBeTrue();
});

it('entrada fuera de geocerca: se acepta, se marca con la distancia y avisa sólo a quien tiene el permiso y alcance', function () {
    Notification::fake();
    $manager = $this->userIn($this->org, PermissionCatalog::ROLE_BRANCH_MANAGER);
    $manager->branches()->attach($this->branch->id, ['organization_id' => $this->org->id]);
    $hr = $this->userIn($this->org, PermissionCatalog::ROLE_HR_ADMIN, allBranches: true);
    $otherBranch = Branch::query()->create(['code' => 'NORTE', 'name' => 'Norte']);
    $foreignManager = $this->userIn($this->org, PermissionCatalog::ROLE_BRANCH_MANAGER);
    $foreignManager->branches()->attach($otherBranch->id, ['organization_id' => $this->org->id]);
    $direction = $this->userIn($this->org, PermissionCatalog::ROLE_DIRECTION, allBranches: true);

    $response = onlinePunch('clock_in', 1500)->assertCreated();

    $response->assertJsonPath('data.punch.status', 'flagged');
    expect($response->json('data.punch.anomalies'))->toContain('outside_geofence');
    $punch = Punch::query()->where('uuid', $response->json('data.punch.uuid'))->firstOrFail();
    expect($punch->distance_meters)->toBeGreaterThan(1400)->toBeLessThan(1600);

    $alert = ComplianceAlert::query()->where('employee_id', $this->emp->id)->where('rule_code', 'outside_geofence')->firstOrFail();
    expect($alert->data['punches'][0]['punch_uuid'])->toBe($punch->uuid);

    Notification::assertSentTo([$manager, $hr], GeofenceAlertNotification::class, function (GeofenceAlertNotification $n) use ($manager) {
        return $n->typeLabel === 'Entrada' && $n->branchName === 'Matriz' && str_contains($n->body($manager), 'km');
    });
    Notification::assertNotSentTo([$foreignManager, $direction, $this->user], GeofenceAlertNotification::class);
});

it('salida fuera de geocerca también alerta; comida fuera de geocerca no', function () {
    Notification::fake();
    $manager = $this->userIn($this->org, PermissionCatalog::ROLE_BRANCH_MANAGER);
    $manager->branches()->attach($this->branch->id, ['organization_id' => $this->org->id]);

    onlinePunch('clock_in')->assertCreated()->assertJsonPath('data.punch.status', 'accepted');
    $this->travel(3)->hours();
    $lunch = onlinePunch('break_start', 5000)->assertCreated();
    expect($lunch->json('data.punch.anomalies'))->not->toContain('outside_geofence');
    $this->travel(1)->hours();
    onlinePunch('break_end', 5000)->assertCreated()->assertJsonPath('data.punch.status', 'accepted');
    Notification::assertNotSentTo($manager, GeofenceAlertNotification::class);

    $this->travel(4)->hours();
    onlinePunch('clock_out', 800)->assertCreated()->assertJsonPath('data.punch.status', 'flagged');
    Notification::assertSentTo($manager, GeofenceAlertNotification::class, fn ($n) => $n->typeLabel === 'Salida');
});

it('marcaje sin conexión con hora antigua y verificación facial obligatoria: se acepta en revisión y queda auditado', function () {
    AttendancePolicy::query()->where('is_default', true)->update(['face_verification_required' => true]);
    $deviceTime = now()->subHours(5)->utc()->format('Y-m-d\TH:i:s.v\Z');

    $response = $this->mobile('POST', '/sync/punches', ['punches' => [$this->signedPunch('clock_in', null, ['device_time' => $deviceTime])]])->assertOk();

    $result = $response->json('data.results.0');
    expect($result['result'])->toBe('created')
        ->and($result['punch']['captured_offline'])->toBeTrue()
        ->and($result['punch']['device_time'])->toBe('2026-11-17T11:00:00Z')
        ->and($result['punch']['server_time'])->toBe('2026-11-17T16:00:00Z')
        ->and($result['punch']['status'])->toBe('flagged')
        ->and($result['punch']['anomalies'])->toContain('face_not_verified')
        ->and(AuditLog::query()->where('action', 'punch.offline_without_face')->exists())->toBeTrue();

    // En línea la verificación facial se sigue exigiendo.
    $this->travel(3)->hours();
    $this->assertApiError($this->mobile('POST', '/attendance/punches', $this->signedPunch('break_start', $this->challenge())), 422, 'policy_violation');
});

it('sin conexión: hora del dispositivo coherente es la oficial; en el futuro queda por revisar con hora de recepción', function () {
    $ok = $this->signedPunch('clock_in', null, ['device_time' => '2026-11-17T15:10:00.000Z']);
    $future = $this->signedPunch('break_start', null, ['device_time' => '2026-11-17T16:30:00.000Z']);

    $results = $this->mobile('POST', '/sync/punches', ['punches' => [$ok, $future]])->assertOk()->json('data.results');

    expect($results[0]['punch']['official_time'])->toBe('2026-11-17T15:10:00Z')
        ->and($results[0]['punch']['status'])->toBe('accepted')
        ->and($results[1]['punch']['official_time'])->toBe('2026-11-17T16:00:00Z')
        ->and($results[1]['punch']['anomalies'])->toContain('time_under_review', 'clock_skew')
        ->and(ComplianceAlert::query()->where('rule_code', 'offline_time_review')->value('severity')->value)->toBe('critical');
});
