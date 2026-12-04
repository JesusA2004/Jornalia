<?php

namespace App\Domain\Reports;

use App\Domain\Audit\AuditLogger;
use App\Domain\Security\AccessScope;
use App\Models\Attachment;
use App\Models\AttendanceSheet;
use App\Models\ReportExport;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Control de firma de la lista semanal (ficha 06, punto 8).
 *
 * Al generar el PDF se registra cada hoja (folio y sello); RH marca como
 * entregada la lista firmada subiendo el escaneo. Las hojas de semanas ya
 * cerradas sin escaneo quedan como pendientes. Nada se elimina: un escaneo
 * nuevo sustituye la referencia y el anterior permanece en `attachments` y en
 * la bitácora.
 */
final class SignedSheets
{
    public const ATTACHMENT_CATEGORY = 'signed_attendance_sheet';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly AccessScope $scope,
    ) {}

    /**
     * Registra (o actualiza) la hoja emitida. Si ya se entregó firmada, se
     * conserva el sello firmado y sólo se cuenta la reimpresión.
     *
     * @param  array<string, mixed>  $sheet  hoja de WeeklySheets::sheets()
     */
    public function record(array $sheet, int $organizationId, ?User $user, ?ReportExport $export): AttendanceSheet
    {
        $model = AttendanceSheet::query()->withTrashed()->withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('employee_id', $sheet['employee_id'])
            ->whereDate('week_start', $sheet['week_start'])
            ->first();

        if ($model === null) {
            return AttendanceSheet::query()->withoutGlobalScopes()->create([
                'organization_id' => $organizationId,
                'employee_id' => $sheet['employee_id'],
                'week_start' => $sheet['week_start'],
                'folio' => $sheet['folio'],
                'seal' => $sheet['seal'],
                'status' => AttendanceSheet::PENDING,
                'generations' => 1,
                'generated_at' => now(),
                'generated_by' => $user?->id,
                'report_export_id' => $export?->id,
            ]);
        }

        if ($model->trashed()) {
            $model->restore();
        }
        $model->forceFill([
            'generations' => $model->generations + 1,
            'generated_at' => now(),
            'generated_by' => $user?->id,
            'report_export_id' => $export !== null ? $export->id : $model->report_export_id,
            // Una vez firmada, la hoja entregada no cambia de sello.
            ...($model->status === AttendanceSheet::SIGNED ? [] : ['seal' => $sheet['seal'], 'folio' => $sheet['folio']]),
        ])->save();

        return $model;
    }

    /**
     * Registra la lista firmada (escaneo PDF o imagen).
     */
    public function registerSigned(AttendanceSheet $sheet, UploadedFile $file, User $user, ?string $notes = null): AttendanceSheet
    {
        $dir = "listas-semanales/{$sheet->organization_id}/".$sheet->week_start->format('Y-m-d');
        $path = (string) $file->store($dir, 'local');

        return DB::transaction(function () use ($sheet, $file, $user, $notes, $path) {
            $attachment = Attachment::query()->create([
                'organization_id' => $sheet->organization_id,
                'attachable_type' => $sheet->getMorphClass(),
                'attachable_id' => $sheet->id,
                'category' => self::ATTACHMENT_CATEGORY,
                'disk' => 'local',
                'path' => $path,
                'original_name' => Str::limit($file->getClientOriginalName(), 250, ''),
                'mime' => (string) $file->getMimeType(),
                'size' => (int) $file->getSize(),
                'sha256' => hash_file('sha256', Storage::disk('local')->path($path)),
                'uploaded_by' => $user->id,
            ]);
            $before = ['status' => $sheet->status, 'signed_attachment_id' => $sheet->signed_attachment_id];
            $sheet->forceFill([
                'status' => AttendanceSheet::SIGNED,
                'signed_attachment_id' => $attachment->id,
                'signed_seal' => $sheet->signed_seal ?? $sheet->seal,
                'signed_received_at' => now(),
                'received_by' => $user->id,
                'notes' => $notes !== null && trim($notes) !== '' ? Str::limit(trim($notes), 500, '') : $sheet->notes,
            ])->save();

            $this->audit->log('attendance_sheet.signed_registered', $sheet, "Registró la lista semanal firmada {$sheet->folio}", [
                'folio' => $sheet->folio, 'attachment_id' => $attachment->id, 'sha256' => $attachment->sha256, 'seal' => $sheet->signed_seal,
            ], $sheet->organization_id, $before, ['status' => $sheet->status, 'signed_attachment_id' => $attachment->id]);

            return $sheet;
        });
    }

    /**
     * Hojas emitidas en el alcance del usuario y del periodo.
     *
     * @return Builder<AttendanceSheet>
     */
    public function query(User $user, ReportParameters $p): Builder
    {
        $q = AttendanceSheet::query()
            ->whereBetween('week_start', [$p->from->startOfWeek(CarbonImmutable::MONDAY)->toDateString(), $p->to->toDateString()]);
        $this->scope->scopeByEmployee($q, $user);
        $q->when($p->employeeId, fn ($w) => $w->where('employee_id', $p->employeeId))
            ->when($p->employeeIds !== [], fn ($w) => $w->whereIn('employee_id', $p->employeeIds));

        return $q;
    }

    /**
     * Resumen de control: emitidas, firmadas y pendientes (sólo semanas ya
     * terminadas cuentan como pendientes).
     *
     * @return array{issued:int, signed:int, pending:int}
     */
    public function summary(User $user, ReportParameters $p, CarbonImmutable $today): array
    {
        $issued = (clone $this->query($user, $p))->count();
        $signed = (clone $this->query($user, $p))->where('status', AttendanceSheet::SIGNED)->count();
        $pending = (clone $this->query($user, $p))->where('status', AttendanceSheet::PENDING)
            ->whereDate('week_start', '<=', $today->startOfWeek(CarbonImmutable::MONDAY)->subWeek()->toDateString())->count();

        return ['issued' => $issued, 'signed' => $signed, 'pending' => $pending];
    }
}
