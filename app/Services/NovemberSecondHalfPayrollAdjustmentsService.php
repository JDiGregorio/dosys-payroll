<?php

namespace App\Services;

use App\Models\DailyTimeReview;
use App\Models\Employee;
use App\Models\HubstaffTimeEntry;
use App\Models\PayrollPeriod;
use App\Models\TrackabiDailyActivity;
use App\Models\TrackabiDayExclusion;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class NovemberSecondHalfPayrollAdjustmentsService
{
    private const SOURCE = 'period_13_supervised_time';

    private const CONFIRMED_HOURS = [
        33 => ['2026-11-11' => 8],
        77 => ['2026-11-13' => 8, '2026-11-16' => 8, '2026-11-21' => 12],
    ];

    public function adjustExpectation(DailyTimeReview $review, Employee $employee): void
    {
        if (! $review->payrollPeriod || ! $this->isTarget($review->payrollPeriod)
            || $review->verified_tracked_source !== self::SOURCE) {
            return;
        }

        $date = $review->date->toDateString();
        if (! isset(self::CONFIRMED_HOURS[$employee->id][$date])) {
            return;
        }

        $ordinary = $employee->id === 77 ? 11 : 8;
        $overtime = 1;
        $review->scheduled_work_day = true;
        $review->expected_ordinary_seconds = $ordinary * 3600;
        $review->expected_seconds = $ordinary * 3600;
        $review->preassigned_overtime_seconds = $overtime * 3600;
        $review->assigned_overtime_seconds = $overtime * 3600;
        $review->expected_paid_seconds = ($ordinary + $overtime) * 3600;
        $review->expected_hubstaff_seconds = $review->expected_paid_seconds;
        $review->paid_time_not_tracked_seconds = 0;
    }

    public function preview(PayrollPeriod $period): array
    {
        $this->assertOpen($period);
        $rows = [];
        foreach ([[8, '2026-11-16', 'OFF'], [33, '2026-11-11', '8:00 de 9:00'],
            [77, '2026-11-13', '8:00 de 12:00'], [77, '2026-11-16', '8:00 de 12:00'],
            [77, '2026-11-21', '12:00 de 12:00']] as [$id, $date, $action]) {
            $review = $this->review($period, $id, $date);
            $rows[] = [$id, $date, $action, $review->status, (int) $review->payable_seconds];
        }

        return ['days' => $rows, 'maternity_days' => DailyTimeReview::query()
            ->where('payroll_period_id', $period->id)->where('employee_id', 27)->count()];
    }

    public function apply(PayrollPeriod $period): array
    {
        return DB::transaction(function () use ($period): array {
            $locked = PayrollPeriod::query()->lockForUpdate()->findOrFail($period->id);
            $this->assertOpen($locked);
            $changed = ['off' => 0, 'confirmed_time' => 0, 'maternity_off' => 0];
            $affected = [];

            $lourdes = Employee::query()->findOrFail(8);
            $this->assertName($lourdes, 'Lourdes');
            $review = $this->review($locked, 8, '2026-11-16');
            $key = ['payroll_period_id' => $locked->id, 'employee_id' => 8, 'date' => '2026-11-16'];
            if (! TrackabiDayExclusion::query()->where($key)->exists()) {
                $this->assertUnadjusted($review);
                TrackabiDayExclusion::query()->create($key + [
                    'reason' => 'Día libre confirmado, período 13.',
                    'archived_insights' => TrackabiDailyActivity::query()->where('payroll_period_id', $locked->id)
                        ->where('employee_id', 8)->whereDate('activity_date', '2026-11-16')->get()
                        ->map(fn (TrackabiDailyActivity $row): array => $row->getAttributes())->all(),
                    'excluded_by' => auth()->id(),
                ]);
                HubstaffTimeEntry::query()->where('payroll_period_id', $locked->id)
                    ->where('employee_id', 8)->whereDate('date', '2026-11-16')
                    ->whereIn('source_provider', ['trackabi', 'trackabi_api'])->update(['active' => false]);
                TrackabiDailyActivity::query()->where('payroll_period_id', $locked->id)
                    ->where('employee_id', 8)->whereDate('activity_date', '2026-11-16')->delete();
                $review->fill(['paid_day_off' => true, 'off_worked' => false,
                    'off_worked_verified_seconds' => 0, 'verified_tracked_seconds' => 0,
                    'verified_tracked_source' => 'period_13_day_exclusion',
                    'verified_tracked_note' => 'Día OFF confirmado; actividad original archivada.',
                    'estimated_lost_seconds' => 0, 'supervisor_adjustment_seconds' => 0,
                    'justified_absence_seconds' => 0, 'unjustified_absence_seconds' => 0,
                    'status' => 'revisado_supervisor',
                    'supervisor_comment' => trim((string) $review->supervisor_comment.' Día OFF confirmado.'),
                ])->save();
                $changed['off']++;
                $affected[8] = $lourdes;
            } elseif (! $review->paid_day_off) {
                throw new RuntimeException('Lourdes 16/11 tiene exclusión pero no está OFF.');
            }

            foreach (self::CONFIRMED_HOURS as $id => $days) {
                $employee = Employee::query()->findOrFail($id);
                $this->assertName($employee, $id === 33 ? 'Seily' : 'Denisha');
                foreach ($days as $date => $hours) {
                    $review = $this->review($locked, $id, $date);
                    if ($review->verified_tracked_source === self::SOURCE) {
                        if ((int) $review->verified_tracked_seconds !== $hours * 3600) {
                            throw new RuntimeException("Tiempo confirmado distinto en {$employee->name} {$date}.");
                        }
                        if ($id === 77 && $hours === 8
                            && ((int) $review->expected_paid_seconds !== 43200
                                || (int) $review->estimated_lost_seconds !== 4 * 3600
                                || (int) $review->unjustified_absence_seconds !== 4 * 3600)) {
                            if ((int) $review->justified_absence_seconds !== 0
                                || (int) $review->supervisor_adjustment_seconds !== 0) {
                                throw new RuntimeException("{$employee->name} {$date} tiene una nueva revisión manual; no se cambió.");
                            }
                            $review->estimated_lost_seconds = 4 * 3600;
                            $review->unjustified_absence_seconds = 4 * 3600;
                            $review->save();
                            $changed['confirmed_time']++;
                            $affected[$id] = $employee;
                        }
                        continue;
                    }
                    $this->assertUnadjusted($review);
                    $review->fill([
                        'verified_tracked_seconds' => $hours * 3600,
                        'verified_tracked_source' => self::SOURCE,
                        'verified_tracked_note' => 'Horas confirmadas por supervisión para el período 13; importación original intacta.',
                        'verified_tracked_at' => now(),
                        'estimated_lost_seconds' => $id === 33 ? 3600 : ($hours === 8 ? 4 * 3600 : 0),
                        'unjustified_absence_seconds' => $id === 33 ? 3600 : ($hours === 8 ? 4 * 3600 : 0),
                        'status' => 'revisado_supervisor',
                    ]);
                    $this->adjustExpectation($review, $employee);
                    $review->save();
                    $changed['confirmed_time']++;
                    $affected[$id] = $employee;
                }
            }

            $emely = Employee::query()->findOrFail(27);
            $this->assertName($emely, 'Emely');
            $reviews = DailyTimeReview::query()->where('payroll_period_id', $locked->id)
                ->where('employee_id', 27)->lockForUpdate()->get();
            if ($reviews->count() !== 15) {
                throw new RuntimeException('Emely no tiene las 15 revisiones del período.');
            }
            foreach ($reviews as $day) {
                if ($day->verified_tracked_seconds !== null || $day->off_worked
                    || (int) $day->justified_absence_seconds !== 0) {
                    throw new RuntimeException('Emely tiene tiempo o ajuste manual que requiere revisión.');
                }
                if ($day->supervisor_comment && ! str_contains(mb_strtolower($day->supervisor_comment), 'maternidad')) {
                    throw new RuntimeException('Emely tiene un comentario diferente que requiere revisión.');
                }
                if ($day->paid_day_off && str_contains(mb_strtolower((string) $day->supervisor_comment), 'maternidad')) {
                    continue;
                }
                $day->fill(['paid_day_off' => true, 'status' => 'revisado_supervisor',
                    'supervisor_comment' => trim((string) $day->supervisor_comment.' Maternidad: día OFF pagado.'),
                ])->save();
                $changed['maternity_off']++;
                $affected[27] = $emely;
            }

            foreach ($affected as $employee) {
                app(PayrollCalculationService::class)->recalculateEmployeePreservingManual($locked, $employee);
            }

            return $changed;
        });
    }

    private function review(PayrollPeriod $period, int $employeeId, string $date): DailyTimeReview
    {
        return DailyTimeReview::query()->where('payroll_period_id', $period->id)
            ->where('employee_id', $employeeId)->whereDate('date', $date)->lockForUpdate()->sole();
    }

    private function assertUnadjusted(DailyTimeReview $review): void
    {
        if ($review->paid_day_off || $review->off_worked || $review->verified_tracked_seconds !== null
            || (int) $review->justified_absence_seconds !== 0
            || (int) $review->supervisor_adjustment_seconds !== 0
            || $review->supervisor_comment || $review->rrhh_comment) {
            throw new RuntimeException("La revisión #{$review->id} ya tiene ajustes manuales; no se sobrescribió.");
        }
    }

    private function assertName(Employee $employee, string $name): void
    {
        if (! str_contains($employee->name, $name)) {
            throw new RuntimeException("El ID {$employee->id} ya no corresponde a {$name}.");
        }
    }

    private function isTarget(PayrollPeriod $period): bool
    {
        return (int) $period->id === 13
            && $period->starts_at->toDateString() === '2026-11-11'
            && $period->ends_at->toDateString() === '2026-11-25';
    }

    private function assertOpen(PayrollPeriod $period): void
    {
        if (! $this->isTarget($period) || ! in_array($period->status, ['borrador', 'importado', 'en_revision'], true)) {
            throw new RuntimeException('Se requiere el período 13 abierto del 11/11 al 25/11 de 2026.');
        }
    }
}
