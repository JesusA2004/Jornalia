<?php

namespace App\Domain\Incidences;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Catálogo CERRADO de incidencias (PDF pantalla 06; fichas 01 y 02 de RH). RH sólo
 * ajusta, en Configuración › Incidencias, la evidencia y su descripción
 * (justificante), la ruta de autorización y la vigencia; no se agregan tipos
 * nuevos ni se borra ninguno.
 *
 * La falta injustificada NO se captura: la determina el sistema cuando no hay
 * marcaje ni justificación aprobada. Vacaciones conserva su propio módulo.
 * Las omisiones de checada generan una rectificación para firma del colaborador.
 */
final class IncidenceCatalog
{
    /** @var array<string, string> */
    public const EVIDENCE_KINDS = [
        'imss_certificate' => 'Certificado de incapacidad IMSS',
        'authorized_form' => 'Formato de permiso autorizado',
        'death_certificate' => 'Acta de defunción',
        'administrative_record' => 'Acta administrativa',
        'proof' => 'Constancia',
    ];

    /** @var array<string, string> */
    public const APPROVAL_ROUTES = [
        'manager' => 'Jefe inmediato',
        'hr' => 'RH',
        'manager_hr' => 'Jefe inmediato y RH',
    ];

    /**
     * Grupos del selector «¿Qué vas a registrar?» (ficha 01/02), en orden.
     *
     * @var array<string, string>
     */
    public const GROUPS = [
        'disability' => 'Incapacidad',
        'permission' => 'Permiso',
        'justified_absence' => 'Falta justificada',
        'sanction' => 'Falta por sanción',
        'omission' => 'Omisión de checada',
    ];

    /** Tope legal de la suspensión disciplinaria (LFT art. 423 fr. X). */
    public const SANCTION_MAX_DAYS = 8;

    /** Código de la incapacidad por riesgo de trabajo: exige además el formato ST-7. */
    public const WORK_RISK_CODE = 'INCAPACIDAD_RT';

    /**
     * Campos cerrados por tipo. `label` es el texto de la tarjeta en el formulario;
     * `justificante` es la descripción inicial del justificante (RH la ajusta).
     *
     * @var list<array{code:string, name:string, label:string, group:string, category:string, effect:string, evidence:string, folio:bool, route:string, omission:?string, window:?string, max_days:?int, payroll:bool, justificante:string, description:string}>
     */
    public const TYPES = [
        ['code' => 'INCAPACIDAD_EG', 'name' => 'Incapacidad · enfermedad general', 'label' => 'Enfermedad general', 'group' => 'disability', 'category' => 'disability', 'effect' => 'justified', 'evidence' => 'imss_certificate', 'folio' => true, 'route' => 'manager_hr', 'omission' => null, 'window' => null, 'max_days' => null, 'payroll' => true, 'justificante' => 'Certificado de incapacidad del IMSS con folio.', 'description' => 'Certificado IMSS con folio.'],
        ['code' => 'INCAPACIDAD_RT', 'name' => 'Incapacidad · riesgo de trabajo', 'label' => 'Riesgo de trabajo', 'group' => 'disability', 'category' => 'disability', 'effect' => 'justified', 'evidence' => 'imss_certificate', 'folio' => true, 'route' => 'manager_hr', 'omission' => null, 'window' => null, 'max_days' => null, 'payroll' => true, 'justificante' => 'Certificado de incapacidad del IMSS con folio y formato ST-7.', 'description' => 'Certificado IMSS con folio y formato ST-7.'],
        ['code' => 'INCAPACIDAD_MAT', 'name' => 'Incapacidad · maternidad', 'label' => 'Maternidad', 'group' => 'disability', 'category' => 'disability', 'effect' => 'justified', 'evidence' => 'imss_certificate', 'folio' => true, 'route' => 'manager_hr', 'omission' => null, 'window' => null, 'max_days' => null, 'payroll' => true, 'justificante' => 'Certificado de incapacidad del IMSS con folio.', 'description' => 'Certificado IMSS con folio (LFT art. 170).'],
        ['code' => 'PERMISO_LLEGAR_TARDE', 'name' => 'Permiso para llegar tarde', 'label' => 'Llegar tarde', 'group' => 'permission', 'category' => 'leave', 'effect' => 'justified_time', 'evidence' => 'authorized_form', 'folio' => false, 'route' => 'manager', 'omission' => null, 'window' => 'arrival', 'max_days' => null, 'payroll' => false, 'justificante' => 'Constancia de cita, trámite o formato de permiso firmado.', 'description' => 'Justifica el retardo hasta la hora autorizada.'],
        ['code' => 'PERMISO_SALIR_TEMPRANO', 'name' => 'Permiso para salir temprano', 'label' => 'Salir temprano', 'group' => 'permission', 'category' => 'leave', 'effect' => 'justified_time', 'evidence' => 'authorized_form', 'folio' => false, 'route' => 'manager', 'omission' => null, 'window' => 'departure', 'max_days' => null, 'payroll' => false, 'justificante' => 'Constancia de cita, trámite o formato de permiso firmado.', 'description' => 'Justifica la salida anticipada desde la hora autorizada.'],
        ['code' => 'PERMISO_TARDE_Y_TEMPRANO', 'name' => 'Permiso para llegar tarde y salir temprano', 'label' => 'Llegar tarde y salir temprano', 'group' => 'permission', 'category' => 'leave', 'effect' => 'justified_time', 'evidence' => 'authorized_form', 'folio' => false, 'route' => 'manager', 'omission' => null, 'window' => 'both', 'max_days' => null, 'payroll' => false, 'justificante' => 'Constancia de cita, trámite o formato de permiso firmado.', 'description' => 'Justifica el retardo y la salida anticipada.'],
        ['code' => 'PERMISO_CON_GOCE', 'name' => 'Permiso con goce de sueldo', 'label' => 'Con goce de sueldo (día completo)', 'group' => 'permission', 'category' => 'leave', 'effect' => 'paid_absence', 'evidence' => 'authorized_form', 'folio' => false, 'route' => 'manager_hr', 'omission' => null, 'window' => null, 'max_days' => null, 'payroll' => true, 'justificante' => 'Formato de permiso firmado por el jefe inmediato.', 'description' => 'Permiso autorizado con pago.'],
        ['code' => 'PERMISO_SIN_GOCE', 'name' => 'Permiso sin goce de sueldo', 'label' => 'Sin goce de sueldo (día completo)', 'group' => 'permission', 'category' => 'leave', 'effect' => 'unpaid_absence', 'evidence' => 'authorized_form', 'folio' => false, 'route' => 'manager_hr', 'omission' => null, 'window' => null, 'max_days' => null, 'payroll' => true, 'justificante' => 'Formato de permiso firmado por el jefe inmediato.', 'description' => 'Permiso autorizado sin pago.'],
        ['code' => 'LUTO', 'name' => 'Luto', 'label' => 'Luto', 'group' => 'permission', 'category' => 'leave', 'effect' => 'justified', 'evidence' => 'death_certificate', 'folio' => false, 'route' => 'manager_hr', 'omission' => null, 'window' => null, 'max_days' => null, 'payroll' => true, 'justificante' => 'Acta de defunción.', 'description' => 'Con acta de defunción.'],
        ['code' => 'PATERNIDAD', 'name' => 'Licencia de paternidad', 'label' => 'Paternidad', 'group' => 'permission', 'category' => 'leave', 'effect' => 'paid_absence', 'evidence' => 'proof', 'folio' => false, 'route' => 'manager_hr', 'omission' => null, 'window' => null, 'max_days' => null, 'payroll' => true, 'justificante' => 'Acta de nacimiento o constancia de adopción.', 'description' => 'LFT art. 132 fr. XXVII Bis.'],
        ['code' => 'FALTA_JUSTIFICADA', 'name' => 'Falta justificada', 'label' => 'Falta justificada', 'group' => 'justified_absence', 'category' => 'absence', 'effect' => 'justified', 'evidence' => 'proof', 'folio' => false, 'route' => 'manager_hr', 'omission' => null, 'window' => null, 'max_days' => null, 'payroll' => true, 'justificante' => 'Constancia que justifique la ausencia.', 'description' => 'Ausencia justificada con constancia.'],
        ['code' => 'FALTA_SANCION', 'name' => 'Falta por sanción', 'label' => 'Suspensión disciplinaria', 'group' => 'sanction', 'category' => 'absence', 'effect' => 'sanction', 'evidence' => 'administrative_record', 'folio' => false, 'route' => 'manager_hr', 'omission' => null, 'window' => null, 'max_days' => self::SANCTION_MAX_DAYS, 'payroll' => true, 'justificante' => 'Acta administrativa firmada.', 'description' => 'Suspensión de hasta 8 días con acta administrativa (LFT art. 423 fr. X).'],
        ['code' => 'OMISION_ENTRADA', 'name' => 'Omisión de checada · entrada', 'label' => 'Entrada', 'group' => 'omission', 'category' => 'time', 'effect' => 'informative', 'evidence' => 'proof', 'folio' => false, 'route' => 'manager', 'omission' => 'clock_in', 'window' => null, 'max_days' => null, 'payroll' => false, 'justificante' => 'Constancia de la hora real (bitácora, correo o testigo).', 'description' => 'Se resuelve con rectificación firmada por el colaborador.'],
        ['code' => 'OMISION_SALIDA', 'name' => 'Omisión de checada · salida', 'label' => 'Salida', 'group' => 'omission', 'category' => 'time', 'effect' => 'informative', 'evidence' => 'proof', 'folio' => false, 'route' => 'manager', 'omission' => 'clock_out', 'window' => null, 'max_days' => null, 'payroll' => false, 'justificante' => 'Constancia de la hora real (bitácora, correo o testigo).', 'description' => 'Se resuelve con rectificación firmada por el colaborador.'],
    ];

    /**
     * Definición cerrada de un código del catálogo.
     *
     * @return array<string, mixed>|null
     */
    public static function definition(?string $code): ?array
    {
        foreach (self::TYPES as $t) {
            if ($t['code'] === $code) {
                return $t;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        return array_column(self::TYPES, 'code');
    }

    /**
     * Niveles de autorización según la ruta configurada del tipo.
     *
     * @return list<array{level:int, permission:string, label:string}>
     */
    public static function levelsFor(string $route): array
    {
        return match ($route) {
            'manager' => [['level' => 1, 'permission' => 'incidences.approve', 'label' => 'Jefe inmediato']],
            'hr' => [['level' => 1, 'permission' => 'incidences.validate', 'label' => 'RH']],
            default => [
                ['level' => 1, 'permission' => 'incidences.approve', 'label' => 'Jefe inmediato'],
                ['level' => 2, 'permission' => 'incidences.validate', 'label' => 'RH'],
            ],
        };
    }

    /**
     * Ajusta el catálogo de todas las organizaciones (idempotente).
     */
    public static function syncAllOrganizations(): void
    {
        foreach (DB::table('organizations')->pluck('id') as $id) {
            self::syncOrganization((int) $id);
        }
    }

    /**
     * Crea los tipos faltantes, fija los campos cerrados de los existentes y
     * desactiva (sin borrar) los que quedan fuera del catálogo. Los ajustes
     * configurables por RH sólo se inicializan la primera vez.
     */
    public static function syncOrganization(int $organizationId): void
    {
        $now = now();
        $today = $now->toDateString();
        // Las columnas de permisos por hora llegaron después (2026_12_04): migraciones
        // anteriores también sincronizan el catálogo.
        $extended = Schema::hasColumn('incidence_types', 'time_window');

        foreach (self::TYPES as $t) {
            $existing = DB::table('incidence_types')->where('organization_id', $organizationId)->where('code', $t['code'])->first();
            $fixed = [
                'name' => $t['name'],
                'category' => $t['category'],
                'operational_effect' => $t['effect'],
                'description' => $t['description'],
                'omission_punch_type' => $t['omission'],
                'is_system' => true,
                'affects_payroll' => $t['payroll'],
                'updated_at' => $now,
            ] + ($extended ? ['time_window' => $t['window'], 'max_days' => $t['max_days']] : []);

            if ($existing === null) {
                DB::table('incidence_types')->insert($fixed + [
                    'organization_id' => $organizationId,
                    'code' => $t['code'],
                    'requires_evidence' => true,
                    'evidence_kind' => $t['evidence'],
                    'requires_folio' => $t['folio'],
                    'requires_approval' => true,
                    'approval_route' => $t['route'],
                    'employee_requestable' => $t['group'] !== 'sanction' && $t['window'] === null,
                    'active' => true,
                    'created_at' => $now,
                ] + ($extended ? ['evidence_description' => $t['justificante']] : []));

                continue;
            }

            $initial = $existing->evidence_kind === null ? [
                'requires_evidence' => true,
                'evidence_kind' => $t['evidence'],
                'requires_folio' => $t['folio'],
                'requires_approval' => true,
                'approval_route' => $t['route'],
                'employee_requestable' => $t['group'] !== 'sanction' && $t['window'] === null,
            ] : [];
            if ($extended && ($existing->evidence_description ?? null) === null) {
                $initial['evidence_description'] = $t['justificante'];
            }
            DB::table('incidence_types')->where('id', $existing->id)->update($fixed + $initial);
        }

        // Fuera del catálogo: baja lógica por desactivación (el historial se conserva);
        // la vigencia sólo se cierra hoy si no tenía fecha de término.
        $retired = DB::table('incidence_types')
            ->where('organization_id', $organizationId)
            ->whereNotIn('code', self::codes())
            ->where('active', true);
        (clone $retired)->whereNull('valid_to')->update(['valid_to' => $today]);
        $retired->update(['active' => false, 'updated_at' => $now]);
    }
}
