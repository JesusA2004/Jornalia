<?php

namespace App\Domain\Signatures;

use App\Domain\Signatures\Pdf\DesignedPdf;
use App\Models\Device;
use App\Models\DocumentAcknowledgement;
use App\Models\ElectronicSignature;
use App\Models\Employee;
use App\Models\LegalEntity;
use App\Models\Organization;
use App\Models\PolicyDocument;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Constancia en PDF del convenio de registro electrónico (uso del teléfono como
 * registro de asistencia) de un colaborador: datos de la empresa y del colaborador,
 * texto íntegro de la versión aceptada, casilla «Acepto», bloque de firma electrónica
 * (fecha, método, dispositivo, folio y huellas) y, a la derecha, un recuadro en blanco
 * para nombre y firma autógrafa al imprimir (respaldo en papel).
 *
 * Sin firma electrónica se emite la versión vigente para firmar en papel (casilla
 * vacía). Sólo lee: no crea ni modifica firmas ni acuses.
 */
final class AgreementCertificate
{
    public function __construct(
        private readonly RegistrationDocuments $documents,
        private readonly DesignedPdf $pdf,
    ) {}

    /**
     * Datos de la constancia. `null` si la organización no ha publicado el convenio
     * y el colaborador no firmó ninguna versión.
     *
     * @return array<string, mixed>|null
     */
    public function data(Employee $employee): ?array
    {
        $signature = ElectronicSignature::query()
            ->where('employee_id', $employee->id)
            ->where('signable_type', (new PolicyDocument)->getMorphClass())
            ->where('purpose', ElectronicSignature::PURPOSE_REGISTRATION_AGREEMENT)
            ->orderByDesc('signed_at')->orderByDesc('id')
            ->first();

        $doc = $signature !== null
            ? PolicyDocument::query()->withTrashed()->find($signature->signable_id)
            : $this->documents->current(RegistrationDocuments::AGREEMENT);
        if ($doc === null) {
            return null;
        }

        $organization = Organization::query()->find($employee->organization_id);
        $tz = $organization?->timezone ?: 'America/Mexico_City';
        $today = CarbonImmutable::now($tz)->toDateString();
        $employment = $employee->employmentOn($today) ?? $employee->employments()->latest('id')->first();
        $assignment = $employment?->assignmentOn($today) ?? $employment?->assignments()->latest('id')->first();
        $assignment?->loadMissing(['branch:id,name,work_center_id', 'position:id,name', 'workCenter:id,legal_entity_id']);

        $entityId = $employment?->legal_entity_id ?? $assignment?->workCenter?->legal_entity_id;
        $entity = $entityId !== null ? LegalEntity::query()->find($entityId) : null;
        $entity ??= LegalEntity::query()->where('organization_id', $employee->organization_id)->where('active', true)->orderBy('id')->first();

        $ack = $signature !== null ? DocumentAcknowledgement::query()
            ->where('policy_document_id', $doc->id)->where('employee_id', $employee->id)->first() : null;
        $device = $signature?->device_id !== null ? Device::query()->withoutGlobalScopes()->find($signature->device_id) : null;

        return [
            'company' => [
                'legal_name' => $entity->legal_name ?? $organization?->name,
                'rfc' => $entity?->rfc,
                'address' => $entity?->fiscal_address,
                'trade_name' => $organization?->name,
            ],
            'employee' => [
                'name' => $employee->fullName(),
                'number' => $employee->employee_number,
                'branch' => $assignment?->branch?->name,
                'position' => $assignment?->position?->name,
                'kiosk_only' => $employee->usesKioskOnly(),
            ],
            'document' => [
                'title' => $doc->title,
                'version' => $doc->version,
                'sha256' => $doc->sha256,
                'published_at' => $doc->published_at?->setTimezone($tz)->format('d/m/Y'),
                'html' => Str::markdown((string) $doc->body_markdown, ['html_input' => 'escape', 'allow_unsafe_links' => false]),
            ],
            'signature' => $signature === null ? null : [
                'folio' => $signature->uuid,
                'signed_at' => $signature->signed_at->setTimezone($tz)->format('d/m/Y H:i:s'),
                'timezone' => $tz,
                'method' => $signature->method === ElectronicSignature::METHOD_BIOMETRIC ? 'Biometría del teléfono' : 'NIP de firma',
                'statement' => $signature->statement,
                'device' => $device !== null ? trim(($device->model ?? 'Teléfono').' · '.($device->platform ?? '')) : null,
                'ip' => $signature->ip,
                'payload_sha256' => $signature->payload_sha256,
                'hash' => $signature->hash,
                'ack_hash' => $ack?->hash,
            ],
            'generated_at' => CarbonImmutable::now($tz)->format('d/m/Y H:i'),
            'logo' => self::logoDataUri(),
        ];
    }

    /**
     * HTML de una o varias constancias (una por página).
     *
     * @param  list<array<string, mixed>>  $items
     */
    public function html(array $items): string
    {
        return view('documents.agreement-certificate', ['items' => $items])->render();
    }

    /**
     * PDF de las constancias de los colaboradores (omite a quien no tenga convenio).
     *
     * @param  iterable<Employee>  $employees
     * @return array{pdf: string, count: int, engine: string|null}|null
     */
    public function pdf(iterable $employees): ?array
    {
        $items = [];
        foreach ($employees as $employee) {
            $data = $this->data($employee);
            if ($data !== null) {
                $items[] = $data;
            }
        }
        if ($items === []) {
            return null;
        }

        $pdf = $this->pdf->render($this->html($items));

        return ['pdf' => $pdf, 'count' => count($items), 'engine' => $this->pdf->lastEngine];
    }

    private static function logoDataUri(): ?string
    {
        $path = public_path('brand/mrclock.png');

        return is_file($path) ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($path)) : null;
    }
}
