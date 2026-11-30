<?php

use App\Models\DailyTimeReview;
use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Services\AugustSecondHalfPayrollCorrectionsService;
use App\Services\EmployeeScheduleTransitionService;
use App\Services\EmployeeTrainingHoursAdjustmentService;
use App\Services\JulySecondHalfPayrollCorrectionsService;
use App\Services\PalmettoDebtCollectionsScheduleCorrectionService;
use App\Services\OctoberFirstHalfTimeCorrectionService;
use App\Services\OctoberSecondHalfTimeCorrectionService;
use App\Services\MarcoOctoberSecondHalfOvertimeCorrectionService;
use App\Services\OctoberFirstHalfBonusClassificationService;
use App\Services\NovemberFirstHalfPayrollAdjustmentsService;
use App\Services\NovemberSecondHalfPayrollAdjustmentsService;
use App\Services\PayrollCalculationService;
use App\Services\RotatingScheduleCorrectionService;
use App\Services\SeptemberFirstHalfPayrollCorrectionsService;
use App\Services\SeptemberSecondHalfTimeCorrectionService;
use App\Services\TimeParserService;
use App\Services\Trackabi\HistoricalLostTimeEstimator;
use App\Services\Trackabi\HistoricalTimeAnalysis;
use App\Services\Trackabi\TrackabiDirectImportService;
use App\Services\Trackabi\TrackabiImportService;
use App\Services\Trackabi\TrackabiPaidTimePolicyPreviewService;
use App\Services\Trackabi\TrackabiActivityCoverageService;
use App\Services\Trackabi\TrackabiPaidTimePolicyApplyService;
use Carbon\Carbon;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require __DIR__.'/trackabi-direct.php';

Artisan::command('payroll:adjust-november-second-half {--period=13} {--apply : Guarda los ajustes; sin esta opción solo muestra la vista previa}', function (NovemberSecondHalfPayrollAdjustmentsService $service): int {
    try {
        $period = PayrollPeriod::query()->findOrFail((int) $this->option('period'));
        $preview = $service->preview($period);
        $this->table(['Empleado ID', 'Fecha', 'Ajuste', 'Estado actual', 'Pagables actuales (s)'], $preview['days']);
        $this->line('Emely: '.$preview['maternity_days'].' días a verificar como OFF por maternidad.');
        if (! $this->option('apply')) {
            $this->info('Vista previa; no se modificaron datos.');

            return self::SUCCESS;
        }
        foreach ($service->apply($period) as $label => $count) {
            $this->line("{$label}: {$count}");
        }

        return self::SUCCESS;
    } catch (\Throwable $exception) {
        $this->error($exception->getMessage());

        return self::FAILURE;
    }
})->purpose('Ajustes acotados del período 13 para Lourdes, Seily, Emely y Denisha.');

Artisan::command('payroll:adjust-november-first-half {--period=12} {--apply : Guarda ajustes; sin esta opción solo muestra la vista previa}', function (NovemberFirstHalfPayrollAdjustmentsService $service): int {
    try {
        $period = PayrollPeriod::query()->findOrFail((int) $this->option('period'));
        $preview = $service->preview($period);
        $this->line('OFF: '.count($preview['off_days']).'; Marco: '.count($preview['marco'])
            .'; Denisha: '.count($preview['denisha']['work']).' jornadas y '.count($preview['denisha']['off']).' OFF.');
        $this->table(['Empleado', 'Fecha', 'Acción'], [
            ...array_map(fn (array $day): array => [$day[0], $day[1], 'OFF / excluir Trackabi'], $preview['off_days']),
            ...array_map(fn (string $date, int $hours): array => ['Marco Lara', $date, "{$hours}:00 supervisadas"],
                array_keys($preview['marco']), array_values($preview['marco'])),
            ...array_map(fn (string $date, int $hours): array => ['Denisha Buckley', $date, "{$hours}:00 supervisadas / día completo sin OT"],
                array_keys($preview['denisha']['work']), array_values($preview['denisha']['work'])),
            ...array_map(fn (string $date): array => ['Denisha Buckley', $date, 'OFF pagado'], $preview['denisha']['off']),
        ]);
        $this->line("Reclasificación: {$preview['lunch_deductions']} almuerzos, {$preview['rap_deductions']} RAP, {$preview['marketing_bonuses']} bonos Marketing.");
        if (! $this->option('apply')) {
            $this->info('Vista previa; no se modificaron datos.');

            return self::SUCCESS;
        }
        foreach ($service->apply($period) as $label => $count) {
            $this->line("{$label}: {$count}");
        }

        return self::SUCCESS;
    } catch (\Throwable $exception) {
        $this->error($exception->getMessage());

        return self::FAILURE;
    }
})->purpose('Ajustes auditables del período 12 sin sobrescribir revisiones ajenas.');

Artisan::command('payroll:cap-marco-october-ot {--period=11} {--refresh-days : Recalcula solo el conteo de días de Marco sin cambiar importes} {--apply : Guarda el ajuste solicitado}', function (MarcoOctoberSecondHalfOvertimeCorrectionService $correction, TimeParserService $parser): int {
    $period = PayrollPeriod::query()->findOrFail((int) $this->option('period'));
    if ($this->option('refresh-days')) {
        $current = \App\Models\PayrollResult::query()->where('payroll_period_id', $period->id)
            ->whereHas('employee', fn ($query) => $query->where('name', 'Marco Antonio Lara'))
            ->value('worked_days');
        $this->line('Marco: días actuales '.($current ?? 'N/D').'; objetivo 15.00. Los importes deben quedar intactos.');
        if (! $this->option('apply')) {
            $this->info('Vista previa: no se modificaron datos.');

            return self::SUCCESS;
        }
        $result = $correction->refreshWorkedDays($period);
        $this->info("Días actualizados: {$result['before']} -> {$result['after']}.");

        return self::SUCCESS;
    }
    $rows = $correction->preview($period);
    $this->table(['Fecha', 'OT actual', 'OT propuesto', 'Pagable actual', 'Estado'], array_map(fn (array $row): array => [
        $row['date'], $parser->secondsToHourMinute($row['current_overtime_seconds']),
        $parser->secondsToHourMinute($row['proposed_overtime_seconds']),
        $parser->secondsToHourMinute($row['current_payable_seconds']), $row['status'],
    ], $rows));
    $this->line('Los registros Trackabi y el OT de 18/10 y 24/10 permanecen intactos.');
    if (! $this->option('apply')) {
        $this->info('Vista previa: no se modificaron datos.');

        return self::SUCCESS;
    }
    $this->info('Días ajustados: '.$correction->apply($period));

    return self::SUCCESS;
})->purpose('Limita a 1:00 el OT de Marco en tres días del período 11.');

Artisan::command('payroll:correct-october-second-half {--period=11} {--apply : Guarda los ajustes y recalcula únicamente los empleados afectados}', function (OctoberSecondHalfTimeCorrectionService $correction, TimeParserService $parser): int {
    $period = PayrollPeriod::query()->findOrFail((int) $this->option('period'));
    $rows = $correction->preview($period);
    $this->table(['Empleado', 'Fecha', 'Acción', 'Actividad', 'Pagable actual', 'Estado'], array_map(fn (array $row): array => [
        $row['employee'], $row['date'], $row['action'],
        $row['measured_seconds'] === null ? 'N/D' : $parser->secondsToHourMinute((int) $row['measured_seconds']),
        $parser->secondsToHourMinute($row['current_payable_seconds']), $row['status'],
    ], $rows));
    $this->line('Marco: sin modificación; su distribución flexible actual ya limita el OT a 10 h por semana.');
    if (! $this->option('apply')) {
        $this->info('Vista previa: no se modificaron datos.');

        return self::SUCCESS;
    }
    $this->info('Ajustes guardados: '.$correction->apply($period));

    return self::SUCCESS;
})->purpose('Ajustes acotados del período 11: OFF, Kelvin, Elalf y Francisco.');

Artisan::command('payroll:classify-october-bonuses {--period=10} {--apply : Reclasifica sin recalcular la planilla}', function (OctoberFirstHalfBonusClassificationService $service): int {
    $period = PayrollPeriod::query()->findOrFail((int) $this->option('period'));
    $rows = $service->preview($period);
    $this->table(['ID', 'Tipo actual', 'Tipo nuevo', 'Descripcion actual', 'Monto', 'Valido'], array_map(fn (array $row): array => [
        $row['id'], $row['from'], $row['to'], $row['description'], $row['amount'], $row['valid'] ? 'Si' : 'NO',
    ], $rows));
    $this->line('Bonos: '.count($rows).'. No se modifican montos ni resultados de planilla.');
    if (! $this->option('apply')) {
        $this->info('Vista previa: no se modificaron datos.');

        return self::SUCCESS;
    }
    if (in_array(false, array_column($rows, 'valid'), true)) {
        $this->error('Hay bonos manuales inesperados. No se modificaron datos.');

        return self::FAILURE;
    }
    $this->info('Bonos reclasificados: '.$service->apply($period));

    return self::SUCCESS;
})->purpose('Reclasifica bonos del periodo 10 sin recalcular ni cambiar importes.');

Artisan::command('payroll:correct-october-first-half {--period=10} {--apply : Guarda las correcciones y recalcula solo los empleados afectados} {--refresh-marco-days : Actualiza únicamente el conteo de días de Marco sin cambiar importes}', function (OctoberFirstHalfTimeCorrectionService $correction, TimeParserService $parser): int {
    $period = PayrollPeriod::query()->findOrFail((int) $this->option('period'));
    if ($this->option('refresh-marco-days')) {
        $before = \App\Models\PayrollResult::query()->where('payroll_period_id', $period->id)
            ->whereHas('employee', fn ($query) => $query->where('name', 'Marco Antonio Lara'))
            ->value('worked_days');
        $this->line('Marco: días actuales '.($before ?? 'N/D').'; objetivo 15.00. No se modificarán importes.');
        if (! $this->option('apply')) {
            $this->info('Vista previa: no se modificaron datos.');

            return self::SUCCESS;
        }
        $result = $correction->refreshMarcoWorkedDays($period);
        $this->info("Días de Marco actualizados: {$result['before']} -> {$result['after']}.");

        return self::SUCCESS;
    }
    $rows = $correction->preview($period);
    $this->table(['Empleado', 'Fecha', 'Accion', 'Timer original', 'Verificado', 'Estado'], $rows->map(fn (array $row): array => [
        $row['employee'], $row['date'], $row['action'],
        $parser->secondsToHourMinute($row['raw_seconds']),
        $row['verified_seconds'] === null ? 'OFF' : $parser->secondsToHourMinute($row['verified_seconds']),
        $row['status'],
    ])->all());
    if (! $this->option('apply')) {
        $this->info('Vista previa: no se modificaron datos.');

        return self::SUCCESS;
    }
    $this->info('Correcciones aplicadas: '.$correction->apply($period));

    return self::SUCCESS;
})->purpose('Corrige OFF, Elalf y OT de Marco solo en el periodo 10.');

Artisan::command('payroll:correct-september-second-half-tracking {--period=9} {--apply : Aplica horas verificadas y recalcula a Elalf y Marco}', function (SeptemberSecondHalfTimeCorrectionService $correction, TimeParserService $parser): int {
    $period = PayrollPeriod::query()->findOrFail((int) $this->option('period'));
    $rows = $correction->preview($period);

    $this->table(['Empleado', 'Fecha', 'Timer importado', 'Verificado', 'Estado', 'Justificado'], $rows->map(fn (array $row): array => [
        $row['employee'],
        $row['date'],
        $parser->secondsToHourMinute($row['raw_seconds']),
        $parser->secondsToHourMinute($row['verified_seconds']),
        $row['status'],
        $parser->secondsToHourMinute($row['justified_seconds']),
    ])->all());
    $this->line('Marco: las horas de fin de semana se asignan primero como extra, hasta el saldo de 10 horas de cada semana. El saldo considera horas extra ya pagadas en otros períodos.');

    if (! $this->option('apply')) {
        $this->info('Vista previa: no se modificaron datos.');

        return self::SUCCESS;
    }

    $changed = $correction->apply($period);
    $this->info($changed > 0
        ? "Horas verificadas actualizadas: {$changed}. Se recalcularon únicamente Elalf y Marco."
        : 'Las horas verificadas ya estaban aplicadas; no se modificaron datos.');

    return self::SUCCESS;
})->purpose('Corrige tracking verificado y jornada de Elalf/Marco para el período 9.');

Artisan::command('payroll:estimate-trackabi-loss {--period=9} {--employee= : ID del empleado} {--details : Muestra cada fecha} {--refresh-pending : Recalcula solo propuestas pendientes sin ajustes ni justificaciones} {--apply : Guarda las estimaciones y recalcula; por defecto solo vista previa}', function (HistoricalLostTimeEstimator $estimator, TimeParserService $parser): int {
    $period = PayrollPeriod::query()->find((int) $this->option('period'));
    if (! $period || $period->status === 'cerrado'
        || $period->starts_at->toDateString() !== '2026-09-11'
        || $period->ends_at->toDateString() !== '2026-09-25') {
        $this->error('Se requiere un periodo abierto del 11 al 25 de septiembre de 2026.');

        return self::FAILURE;
    }

    $employeeId = $this->option('employee') ? (int) $this->option('employee') : null;
    $refreshPending = (bool) $this->option('refresh-pending');
    $rows = $estimator->plan($period, $employeeId, $refreshPending);
    $this->line('Estimación histórica provisional; timer Trackabi original intacto.');
    $this->line('Días elegibles: '.$rows->count().'; empleados: '.$rows->pluck('employee_id')->unique()->count()
        .'; total estimado: '.$parser->secondsToHourMinute((int) $rows->sum('estimated_lost_seconds')));
    $this->table(['Empleado', 'Días', 'Estimado', 'Muestras históricas'], $rows->groupBy('employee_id')->map(fn ($days) => [
        $days->first()['employee'],
        $days->count(),
        $parser->secondsToHourMinute((int) $days->sum('estimated_lost_seconds')),
        $days->first()['metadata']['sample_days'],
    ])->values()->all());

    if ($this->option('details')) {
        $this->table(['Empleado', 'Fecha', 'Timer', 'Esperado', 'OT', 'Estimado'], $rows->map(fn ($row) => [
            $row['employee'], $row['date'],
            $parser->secondsToHourMinute($row['raw_seconds']),
            $parser->secondsToHourMinute($row['expected_seconds']),
            $parser->secondsToHourMinute($row['overtime_seconds']),
            $parser->secondsToHourMinute($row['estimated_lost_seconds']),
        ])->all());
    }

    if (! $this->option('apply')) {
        $this->info('Vista previa: no se modificaron datos.');

        return self::SUCCESS;
    }

    $applied = $estimator->apply($period, $rows, $refreshPending);
    $this->info("Estimaciones aplicadas: {$applied}. Recalculo realizado solo para empleados afectados.");

    return self::SUCCESS;
})->purpose('Estima provisionalmente pérdidas Trackabi de septiembre con histórico Hubstaff por empleado.');

Artisan::command('payroll:time-history {--period=9} {--history=6,7,8}', function (HistoricalTimeAnalysis $analysis, TimeParserService $parser): int {
    $period = PayrollPeriod::find((int) $this->option('period'));
    if (! $period) {
        $this->error('Periodo no encontrado.');

        return self::FAILURE;
    }
    $ids = array_filter(array_map('intval', explode(',', (string) $this->option('history'))));
    $rows = $analysis->analyze($period, $ids);
    $this->warn('Analisis historico Hubstaff: diferencias antes de justificaciones, NO deducciones ni estimaciones de la quincena actual.');
    $this->table(['Empleado', 'Dias Hubstaff', 'Con diferencia', '%', 'Mediana diferencia', 'Maximo', 'Con justificacion'], array_map(fn ($row) => [
        $row['employee'], $row['days'], $row['short_days'], $row['percentage'] ?? 'N/D',
        $row['median_short_seconds'] === null ? 'N/D' : $parser->secondsToHourMinute($row['median_short_seconds']),
        $row['max_short_seconds'] === null ? 'N/D' : $parser->secondsToHourMinute($row['max_short_seconds']),
        $row['days_with_justification'],
    ], $rows));
    $days = array_sum(array_column($rows, 'days'));
    $shortDays = array_sum(array_column($rows, 'short_days'));
    $this->line("Dias analizados: {$days}; dias con diferencia: {$shortDays}.");
    $this->line('No se modificaron registros, revisiones ni salarios.');

    return self::SUCCESS;
})->purpose('Analiza diferencias historicas reales de Hubstaff sin asignar faltantes a otras fechas.');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('payroll:prepare-september-second-half {--period=9} {--apply}', function (PayrollCalculationService $service, TimeParserService $parser): int {
    $period = PayrollPeriod::find((int) $this->option('period'));
    if (! $period || $period->status === 'cerrado'
        || $period->starts_at->toDateString() !== '2026-09-11'
        || $period->ends_at->toDateString() !== '2026-09-25') {
        $this->error('Se requiere un periodo abierto del 11 al 25 de septiembre de 2026.');

        return self::FAILURE;
    }

    $admins = Employee::whereIn('name', [
        'Jonathan Eduardo Garcia Trujillo', 'Orely Samantha Ramirez Bogran',
    ])->where('active', true)->get();
    if ($admins->count() !== 2) {
        $this->error('No se encontraron exactamente Jonathan y Orely activos. No se aplicaron cambios.');

        return self::FAILURE;
    }

    if ($this->option('apply')) {
        DB::transaction(function () use ($period, $admins, $service): void {
            foreach ($admins as $employee) {
                $employee->update(['paid_without_tracking' => true]);
            }
            $period->update(['limit_payable_to_schedule' => true]);
            $service->recalculatePeriodPreservingManual($period);
        });
    }

    $this->info($this->option('apply') ? 'Politicas aplicadas y periodo recalculado.' : 'Vista previa; no se modificaron datos.');
    $this->line('Politicas: pago completo sin tracker para Jonathan/Orely; limitar pago de registros al horario y extras preasignadas.');
    $reviews = DailyTimeReview::with('employee')->where('payroll_period_id', $period->id)->get();
    $this->table(['Empleado', 'Dias con pago', 'Registrado', 'Esperado pagable', 'Pagable', 'Extra pagable'],
        $reviews->groupBy('employee_id')->map(fn ($rows) => [
            $rows->first()->employee->name,
            $rows->where('payable_seconds', '>', 0)->count(),
            $parser->secondsToHourMinute((int) $rows->sum('hubstaff_total_seconds')),
            $parser->secondsToHourMinute((int) $rows->sum('expected_paid_seconds')),
            $parser->secondsToHourMinute((int) $rows->sum('payable_seconds')),
            $parser->secondsToHourMinute((int) $rows->sum('possible_overtime_seconds')),
        ])->values()->all());
    $excess = $reviews->filter(fn ($r) => ! $r->paid_day_off && $r->payable_seconds > $r->expected_paid_seconds);
    $this->line('Dias con pago superior al limite: '.$excess->count());
    $anomalies = $reviews->filter(fn ($r) => $r->hubstaff_total_seconds > 86400
        || ($r->hubstaff_total_seconds > 0 && ! $r->scheduled_work_day));
    if ($anomalies->isNotEmpty()) {
        $this->warn('Revisar timers mayores a 24h o registros fuera de jornada (se conservan los originales):');
        $this->table(['Empleado', 'Fecha', 'Registrado', 'Pagable'], $anomalies->map(fn ($r) => [
            $r->employee->name, $r->date->toDateString(),
            $parser->secondsToHourMinute($r->hubstaff_total_seconds),
            $parser->secondsToHourMinute($r->payable_seconds),
        ])->values()->all());
    }

    return $this->option('apply') && $excess->isNotEmpty() ? self::FAILURE : self::SUCCESS;
})->purpose('Audita y prepara septiembre 11-25 conservando revisiones y registros originales.');

Artisan::command(
    'payroll:recalculate-period {period_id : ID del período} {--preserve-manual : Confirma que deben preservarse campos manuales}',
    function (PayrollCalculationService $service): int {
        if (! $this->option('preserve-manual')) {
            $this->error('Por seguridad debes agregar --preserve-manual.');

            return self::FAILURE;
        }

        $period = PayrollPeriod::query()->find((int) $this->argument('period_id'));

        if (! $period) {
            $this->error('No existe el período indicado.');

            return self::FAILURE;
        }

        if ($period->status === 'cerrado') {
            $this->error('El período está cerrado y no será modificado.');

            return self::FAILURE;
        }

        try {
            $service->recalculatePeriodPreservingManual($period);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Cálculos actualizados. Se preservaron justificaciones, comentarios, bonos, deducciones, estados y aprobaciones.');

        return self::SUCCESS;
    },
)->purpose('Recalcula un período sin sobrescribir información manual.');

Artisan::command('trackabi:preview-paid-time {--period= : ID del período} {--details : Muestra cada fecha afectada} {--apply : Ajusta revisiones aplicadas proporcionalmente y recalcula el período}', function (TrackabiPaidTimePolicyPreviewService $preview, TrackabiPaidTimePolicyApplyService $applier, TrackabiActivityCoverageService $coverage, TimeParserService $parser): int {
    $period = PayrollPeriod::query()->find((int) $this->option('period'));
    if (! $period || ! $coverage->applies($period)) {
        $this->error('Indica un período de Trackabi Direct con --period.');

        return self::FAILURE;
    }

    $rows = $preview->preview($period);
    $eligible = $rows->filter(fn (array $row): bool => $row['eligible'] && $row['current_allowance_seconds'] !== $row['proposed_allowance_seconds']);
    $applied = $rows->filter(fn (array $row): bool => $row['status'] !== 'pendiente' && $row['current_allowance_seconds'] !== $row['proposed_allowance_seconds']);
    $applicable = $applied->filter(fn (array $row): bool => $row['reviewed_eligible']);
    $unsafe = $applied->reject(fn (array $row): bool => $row['reviewed_eligible']);
    $pendingManual = $rows->filter(fn (array $row): bool => $row['status'] === 'pendiente' && ! $row['eligible']
        && $row['current_allowance_seconds'] !== $row['proposed_allowance_seconds']);

    $this->table(['Campaña', 'Pendientes que cambiarían', 'Faltante actual', 'Faltante propuesto', 'Aplicados ajustables', 'Aplicados manuales'],
        $rows->groupBy('campaign')->map(function ($campaignRows, string $campaign) use ($parser): array {
            $pending = $campaignRows->filter(fn (array $row): bool => $row['eligible'] && $row['current_allowance_seconds'] !== $row['proposed_allowance_seconds']);
            $applied = $campaignRows->filter(fn (array $row): bool => $row['status'] !== 'pendiente' && $row['current_allowance_seconds'] !== $row['proposed_allowance_seconds']);

            return [$campaign, $pending->count(), $parser->secondsToHourMinute((int) $pending->sum('current_shortfall_seconds')),
                $parser->secondsToHourMinute((int) $pending->sum('proposed_shortfall_seconds')),
                $applied->where('reviewed_eligible', true)->count(), $applied->where('reviewed_eligible', false)->count()];
        })->values()->all());

    $this->line('Días pendientes que cambiarían: '.$eligible->count().'. Revisiones aplicadas ajustables: '.$applicable->count()
        .'. Revisiones aplicadas para revisar manualmente: '.$unsafe->count()
        .'. Pendientes con ajustes manuales protegidos: '.$pendingManual->count().'.');
    if ($this->option('details')) {
        $this->table(['Empleado', 'Fecha', 'Estado', 'Crédito actual', 'Crédito propuesto', 'Faltante actual', 'Faltante propuesto', 'Justificado propuesto'],
            $rows->filter(fn (array $row): bool => $row['current_allowance_seconds'] !== $row['proposed_allowance_seconds'])
                ->map(fn (array $row): array => [$row['employee'], $row['date'], $row['eligible'] ? 'Pendiente' : ($row['reviewed_eligible'] ? 'Aplicado ajustable' : 'Manual protegido'),
                    $parser->secondsToHourMinute($row['current_allowance_seconds']), $parser->secondsToHourMinute($row['proposed_allowance_seconds']),
                    $parser->secondsToHourMinute($row['current_shortfall_seconds']), $parser->secondsToHourMinute($row['proposed_shortfall_seconds']),
                    $parser->secondsToHourMinute($row['proposed_justified_seconds'])])->all());
    }
    if (! $this->option('apply')) {
        $this->info('Vista previa: no se modificaron datos.');

        return self::SUCCESS;
    }

    if ($period->status === 'cerrado' || $unsafe->isNotEmpty()) {
        $this->error('Período cerrado o revisiones aplicadas que requieren intervención manual; no se modificaron datos.');

        return self::FAILURE;
    }

    try {
        $changed = $applier->apply($period);
    } catch (Throwable $exception) {
        $this->error($exception->getMessage());

        return self::FAILURE;
    }
    $this->info("Revisiones aplicadas ajustadas proporcionalmente: {$changed}. Período recalculado; comentarios, estados y bonos conservados.");

    return self::SUCCESS;
})->purpose('Previsualiza o aplica créditos de almuerzo/break Trackabi y prorratea justificaciones ya aplicadas.');

Artisan::command(
    'trackabi:import {--period= : ID del período de planilla} {--campaign=all : Campaña o all} {--from= : Fecha inicial YYYY-MM-DD} {--to= : Fecha final YYYY-MM-DD} {--dry-run : Solo muestra vista previa} {--commit : Guarda los registros y recalcula empleados afectados} {--prefer-trackabi-on-conflict : Solo importador legacy} {--estimate-palmetto-real-time : Solo importador legacy} {--estimated-loss-max-minutes=28 : Solo importador legacy}',
    function (TrackabiImportService $service, TrackabiDirectImportService $direct, TimeParserService $parser): int {
        if (config('trackabi.provider') === 'direct') {
            if ($this->option('prefer-trackabi-on-conflict') || $this->option('estimate-palmetto-real-time')) {
                $this->error('Las opciones legacy de MindCloud no se admiten con la API directa.');

                return self::FAILURE;
            }

            $period = PayrollPeriod::query()->find((int) $this->option('period'));
            if (! $period) {
                $this->error('Indica un período válido con --period=ID.');

                return self::FAILURE;
            }
            if ($this->option('dry-run') && $this->option('commit')) {
                $this->error('Usa --dry-run o --commit, no ambos.');

                return self::FAILURE;
            }

            try {
                $from = $this->option('from') ? Carbon::parse((string) $this->option('from')) : null;
                $to = $this->option('to') ? Carbon::parse((string) $this->option('to')) : null;
                $plan = $this->option('dry-run')
                    ? $direct->preview($period, $this->option('campaign'), $from, $to)
                    : $direct->import($period, $this->option('campaign'), $from, $to);
            } catch (Throwable $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            $this->info('Trackabi API directa: '.($this->option('dry-run') ? 'vista previa' : 'importación aplicada'));
            $this->line("Período #{$plan['period_id']}: {$plan['from']} a {$plan['to']}; campaña {$plan['campaign']}.");
            $this->line("Entradas API: {$plan['api_entries']}; empleados mapeados: {$plan['employees_matched']}.");
            $this->line('Tiempo logged: '.$parser->secondsToHourMinuteSecond($plan['total_logged_seconds']));
            $this->line("Insertar: {$plan['would_insert']}; actualizar: {$plan['would_update']}; omitir por revisión: {$plan['would_skip']}.");
            $this->line('Logged time nulo: '.$plan['missing_logged_time']);
            $this->line('Logged time sospechoso (omitido): '.count($plan['suspicious_entries']));
            if ($plan['suspicious_entries'] !== []) {
                $this->table(['Empleado', 'Fecha', 'Entry ID', 'Logged raw', 'Inicio', 'Fin', 'Proyecto', 'Motivo'],
                    array_map(fn ($row): array => [
                        $row['employee'], $row['date_logged'], $row['entry_id'],
                        is_scalar($row['raw_logged_time']) ? (string) $row['raw_logged_time'] : 'N/D',
                        $row['start_time'] ?? 'N/D', $row['end_time'] ?? 'N/D', $row['project'] ?? 'N/D', $row['reason'],
                    ], $plan['suspicious_entries']));
            }
            $this->line('Proyectos sin mapeo: '.count($plan['unmapped_projects']).'; empleados sin mapeo: '.count($plan['unmapped_employees']));
            $this->line("Entradas externas excluidas explícitamente: {$plan['ignored_external_entries']}.");
            $this->line("Entradas omitidas por exclusión empleado-día: {$plan['excluded_day_entries']}.");
            foreach ($plan['special_project_coverage'] as $category => $count) {
                $this->line("Proyecto especial {$category}: {$count} entradas.");
            }
            $this->line('Activity/Insights: no expuesto por la API pública; no se infiere desde logged time.');
            if (! $this->option('dry-run')) {
                $this->line("Entradas escritas: {$plan['written']}; empleados recalculados: {$plan['affected_employees']}.");
            }

            return self::SUCCESS;
        }

        if (config('trackabi.provider') !== 'mindcloud' || ! config('trackabi.mindcloud_enabled')) {
            $this->error('MindCloud está deshabilitado para importaciones de planilla.');

            return self::FAILURE;
        }

        $campaign = (string) $this->option('campaign');
        $fromOption = $this->option('from') ?: config('trackabi.import_from_date');
        $toOption = $this->option('to') ?: config('trackabi.import_to_date');

        if ($this->option('prefer-trackabi-on-conflict')) {
            config(['trackabi.conflict_strategy' => 'trackabi_wins_after_cutoff']);
        }

        if ($this->option('estimate-palmetto-real-time')) {
            config([
                'trackabi.estimate_real_time' => true,
                'trackabi.estimated_loss_max_minutes' => (int) $this->option('estimated-loss-max-minutes'),
            ]);
        }

        if (! $fromOption || ! $toOption) {
            $this->error('Debes indicar --from=YYYY-MM-DD y --to=YYYY-MM-DD.');

            return self::FAILURE;
        }

        if ((bool) $this->option('dry-run') === (bool) $this->option('commit')) {
            $this->error('Debes indicar exactamente una opción: --dry-run o --commit.');

            return self::FAILURE;
        }

        $from = Carbon::parse((string) $fromOption)->startOfDay();
        $to = Carbon::parse((string) $toOption)->startOfDay();
        $period = $this->option('period')
            ? PayrollPeriod::query()->find((int) $this->option('period'))
            : PayrollPeriod::query()
                ->whereDate('starts_at', '<=', $from)
                ->whereDate('ends_at', '>=', $to)
                ->latest('starts_at')
                ->first();

        if (! $period) {
            $this->error('No existe un período que contenga el rango indicado.');

            return self::FAILURE;
        }

        if ($period->status === 'cerrado') {
            $this->error('El período está cerrado y no será modificado.');

            return self::FAILURE;
        }

        $cutover = config('trackabi_direct.cutover_date');
        if ($cutover && $period->ends_at->toDateString() >= $cutover) {
            $this->error('MindCloud no puede importar un período que cruza o sigue el cutover de Trackabi Direct.');

            return self::FAILURE;
        }

        try {
            $plan = $this->option('commit')
                ? $service->import($period, $campaign, $from, $to)
                : $service->preview($period, $campaign, $from, $to);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Trackabi %s para %s, período #%s, %s a %s',
            $this->option('commit') ? 'importado' : 'vista previa',
            $plan['campaign'],
            $plan['period_id'],
            $plan['from'],
            $plan['to'],
        ));
        $this->line('Registros API: '.$plan['raw_entries']);
        $this->line('Registros después de filtrar fechas localmente: '.$plan['date_filtered_entries']);
        $this->line('Registros con loggedTime null: '.$plan['logged_time_null_entries']);
        $this->line('Registros válidos Trackabi: '.$plan['normalized_entries']);
        $this->line('Registros mapeados: '.$plan['mapped_entries']);
        $this->line('Empleados encontrados: '.$plan['employees_found']);
        $this->line('Días empleado encontrados: '.$plan['days_found']);
        $this->line('Total Trackabi bruto: '.$parser->secondsToHourMinute((int) $plan['raw_tracked_seconds']));
        $this->line('Total luego de cap por horario: '.$parser->secondsToHourMinute((int) $plan['capped_seconds']));
        $this->line('Crédito almuerzo/break aplicado: '.$parser->secondsToHourMinute((int) $plan['break_credit_seconds']));
        $this->line('Pérdida histórica estimada aplicada: '.$parser->secondsToHourMinute((int) $plan['estimated_loss_seconds']));
        $this->line('Total Trackabi aplicado: '.$parser->secondsToHourMinute((int) $plan['total_tracked_seconds']));
        $this->line('Total productivo: '.($plan['total_productive_seconds'] === null
            ? 'No enviado por Trackabi'
            : $parser->secondsToHourMinute((int) $plan['total_productive_seconds'])));

        if ($plan['totals_by_employee'] !== []) {
            $this->info('Total por empleado:');
            $this->table(['Empleado', 'Días', 'Bruto', 'Ajustado', 'Break', 'Pérdida'], collect($plan['totals_by_employee'])->map(fn (array $row): array => [
                $row['employee_name'],
                $row['days'],
                $parser->secondsToHourMinute((int) $row['raw_tracked_seconds']),
                $parser->secondsToHourMinute((int) $row['tracked_seconds']),
                $parser->secondsToHourMinute((int) $row['break_credit_seconds']),
                $parser->secondsToHourMinute((int) $row['estimated_loss_seconds']),
            ])->all());
        }

        if ($plan['unmapped'] !== []) {
            $this->warn('Empleados sin mapeo:');
            $this->table(['Email', 'Nombre', 'Fecha'], collect($plan['unmapped'])->map(fn (array $row): array => [
                $row['email'] ?? '',
                $row['name'] ?? '',
                $row['date'] ?? '',
            ])->all());
        }

        if ($plan['conflicts'] !== []) {
            $this->warn('Conflictos Hubstaff/Trackabi detectados:');
            $this->table(['Empleado', 'Fecha', 'Trackabi'], collect($plan['conflicts'])->map(fn (array $row): array => [
                $row['employee_name'],
                $row['date'],
                $parser->secondsToHourMinute((int) $row['tracked_seconds']),
            ])->all());
        }

        if ($plan['protected_reviews'] !== []) {
            $this->warn('Revisiones ya revisadas/aprobadas que NO se modificarán:');
            $this->table(['Empleado', 'Fecha', 'Trackabi'], collect($plan['protected_reviews'])->map(fn (array $row): array => [
                $row['employee_name'],
                $row['date'],
                $parser->secondsToHourMinute((int) $row['tracked_seconds']),
            ])->all());
        }

        if ($plan['manual_reviews'] !== []) {
            $this->warn('Días marcados para revisión manual por activity score bajo/medio: '.count($plan['manual_reviews']));
        }

        if ($this->option('commit')) {
            $this->info('Registros Trackabi creados: '.$plan['created_entries']);
            $this->info('Empleados recalculados: '.count($plan['affected_employees']));
        } else {
            $this->info('Días empleado que se crearían/actualizarían: '.count($plan['importable_reviews']));
            $this->line('Ejecuta el mismo comando con --commit para guardar.');
        }

        return self::SUCCESS;
    },
)->purpose('Importa tiempos de Trackabi por campaña o con --campaign=all para todas.');

Artisan::command(
    'payroll:reconcile-justified-idle {--period= : ID del período de planilla} {--employee= : ID del empleado; opcional} {--include-pending : Incluye revisiones pendientes, útil para correcciones puntuales} {--apply : Aplica el ajuste; sin esta opción solo muestra vista previa}',
    function (PayrollCalculationService $service, TimeParserService $parser): int {
        $period = PayrollPeriod::query()->find((int) $this->option('period'));

        if (! $period) {
            $this->error('Debes indicar un período válido con --period=ID.');

            return self::FAILURE;
        }

        if ($period->status === 'cerrado') {
            $this->error('El período está cerrado y no será modificado.');

            return self::FAILURE;
        }

        $employee = null;
        $employeeOption = $this->option('employee');

        if ($employeeOption !== null && $employeeOption !== '') {
            $employee = Employee::query()->find((int) $employeeOption);

            if (! $employee) {
                $this->error('No existe el empleado indicado con --employee=ID.');

                return self::FAILURE;
            }
        }

        $includePending = (bool) $this->option('include-pending');
        $reviews = DailyTimeReview::query()
            ->with('employee')
            ->where('payroll_period_id', $period->id)
            ->when($employee, fn ($query) => $query->where('employee_id', $employee->id))
            ->where('hubstaff_total_seconds', '>', 0)
            ->where(function ($query) {
                $query
                    ->where('unjustified_idle_seconds', '>', 0)
                    ->orWhere('unjustified_absence_seconds', '>', 0);
            })
            ->orderBy('employee_id')
            ->orderBy('date')
            ->get()
            ->filter(function (DailyTimeReview $review) use ($includePending): bool {
                if (! $includePending && $review->status === 'pendiente') {
                    return false;
                }

                $requiredSeconds = (int) $review->expected_paid_seconds
                    ?: (int) $review->expected_seconds + (int) $review->assigned_overtime_seconds;
                $regularLostSeconds = max(
                    $requiredSeconds
                        - (int) $review->hubstaff_total_seconds
                        - (int) $review->paid_time_not_tracked_seconds,
                    0,
                );
                $roundedRegularLostSeconds = (int) round($regularLostSeconds / 60) * 60;
                $regularWillBeCovered = (int) $review->unjustified_absence_seconds <= 0
                    || (
                        (int) $review->justified_absence_seconds >= $roundedRegularLostSeconds
                        && (int) $review->justified_absence_seconds < $regularLostSeconds
                    );
                $idleWillBeCovered = (int) $review->unjustified_idle_seconds > 0
                    && $regularWillBeCovered;

                return ($regularWillBeCovered && (int) $review->unjustified_absence_seconds > 0)
                    || $idleWillBeCovered;
            })
            ->values();

        $rows = $reviews->map(function (DailyTimeReview $review) use ($parser): array {
            $requiredSeconds = (int) $review->expected_paid_seconds
                ?: (int) $review->expected_seconds + (int) $review->assigned_overtime_seconds;
            $regularLostSeconds = max(
                $requiredSeconds
                    - (int) $review->hubstaff_total_seconds
                    - (int) $review->paid_time_not_tracked_seconds,
                0,
            );

            return [
                'employee_id' => $review->employee_id,
                'employee' => $review->employee?->name,
                'date' => $review->date->toDateString(),
                'status' => $review->status,
                'regular_before' => $parser->secondsToHourMinuteSecond((int) $review->unjustified_absence_seconds),
                'regular_after' => (int) $review->unjustified_absence_seconds > 0
                    ? '0:00:00'
                    : $parser->secondsToHourMinuteSecond((int) $review->unjustified_absence_seconds),
                'idle_before' => $parser->secondsToHourMinute((int) $review->unjustified_idle_seconds),
                'idle_after' => (int) $review->unjustified_idle_seconds > 0
                    ? '0:00'
                    : $parser->secondsToHourMinute((int) $review->unjustified_idle_seconds),
                'regular_lost' => $regularLostSeconds,
            ];
        });

        $this->info("Período: {$period->name} ({$period->id})");
        $this->table(
            ['ID', 'Empleado', 'Fecha', 'Estado', 'Faltante antes', 'Faltante después', 'Idle antes', 'Idle después'],
            $rows->map(fn (array $row): array => [
                $row['employee_id'],
                $row['employee'],
                $row['date'],
                $row['status'],
                $row['regular_before'],
                $row['regular_after'],
                $row['idle_before'],
                $row['idle_after'],
            ])->all(),
        );

        if (! $this->option('apply')) {
            $this->warn('Vista previa únicamente. Agrega --apply para ejecutar la reconciliación.');

            return self::SUCCESS;
        }

        $affectedEmployees = $reviews->pluck('employee')->filter()->unique('id');

        foreach ($reviews as $review) {
            $requiredSeconds = (int) $review->expected_paid_seconds
                ?: (int) $review->expected_seconds + (int) $review->assigned_overtime_seconds;
            $regularLostSeconds = max(
                $requiredSeconds
                    - (int) $review->hubstaff_total_seconds
                    - (int) $review->paid_time_not_tracked_seconds,
                0,
            );
            $roundedRegularLostSeconds = (int) round($regularLostSeconds / 60) * 60;
            $regularWillBeCovered = (int) $review->unjustified_absence_seconds <= 0
                || (
                    (int) $review->justified_absence_seconds >= $roundedRegularLostSeconds
                    && (int) $review->justified_absence_seconds < $regularLostSeconds
                );

            if ($regularWillBeCovered && (int) $review->unjustified_absence_seconds > 0) {
                $review->justified_absence_seconds = $regularLostSeconds;
                $review->unjustified_absence_seconds = 0;
            }

            $review->justified_idle_seconds = min(
                max((int) $review->hubstaff_idle_seconds, 0),
                max((int) $review->justified_idle_seconds, 0) + max((int) $review->unjustified_idle_seconds, 0),
            );

            if ($regularWillBeCovered) {
                $review->unjustified_idle_seconds = 0;
            }

            $review->save();
        }

        foreach ($affectedEmployees as $affectedEmployee) {
            $service->recalculateEmployeePayrollResult($period, $affectedEmployee);
        }

        $this->info('Idle reconciliado y planilla de empleados afectados recalculada.');

        return self::SUCCESS;
    },
)->purpose('Reconcilia idle no justificado cuando el tiempo normal del día ya estaba cubierto por justificación.');

Artisan::command(
    'payroll:apply-edwin-cruz-training-hours {--period=4 : ID del período de planilla} {--employee=63 : ID del empleado} {--apply : Aplica el ajuste; sin esta opción solo muestra vista previa}',
    function (EmployeeTrainingHoursAdjustmentService $service): int {
        $period = PayrollPeriod::query()->find((int) $this->option('period'));
        $employee = Employee::query()->find((int) $this->option('employee'));

        if (! $period) {
            $this->error('Debes indicar un período válido con --period=ID.');

            return self::FAILURE;
        }

        if ($period->status === 'cerrado') {
            $this->error('El período está cerrado y no será modificado.');

            return self::FAILURE;
        }

        if (! $employee) {
            $this->error('Debes indicar un empleado válido con --employee=ID.');

            return self::FAILURE;
        }

        if ((int) $employee->id !== 63) {
            $this->error('Este comando está limitado al caso puntual de Edwin Cruz (employee_id=63).');

            return self::FAILURE;
        }

        try {
            $rows = $this->option('apply')
                ? $service->apply($period, $employee)
                : $service->preview($period, $employee);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Período: {$period->name} ({$period->id})");
        $this->info("Empleado: {$employee->name} ({$employee->id})");
        $this->table(
            ['Fecha', 'Tipo', 'Antes pagable', 'Después pagable', 'Regular', 'Extra', 'Justificado'],
            collect($rows)->map(fn (array $row): array => [
                $row['date'],
                $row['type'],
                $row['before_payable'],
                $row['after_payable'],
                $row['after_regular'],
                $row['after_overtime'],
                $row['justified'],
            ])->all(),
        );

        $this->info($this->option('apply')
            ? 'Ajuste aplicado y planilla del empleado recalculada.'
            : 'Vista previa únicamente. Agrega --apply para ejecutar el ajuste.');

        return self::SUCCESS;
    },
)->purpose('Aplica el ajuste puntual de entrenamiento/transición rotativa de Edwin Cruz para el período 26 junio - 10 julio.');

Artisan::command(
    'payroll:apply-july-second-half-corrections {--period=5 : ID del período de planilla} {--apply : Aplica el ajuste; sin esta opción solo muestra vista previa}',
    function (JulySecondHalfPayrollCorrectionsService $service): int {
        $period = PayrollPeriod::query()->find((int) $this->option('period'));

        if (! $period) {
            $this->error('Debes indicar un período válido con --period=ID.');

            return self::FAILURE;
        }

        try {
            $rows = $this->option('apply')
                ? $service->apply($period)
                : $service->preview($period);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Período: {$period->name} ({$period->id})");
        $this->table(
            ['ID', 'Empleado', 'Acción', 'Antes', 'Después'],
            collect($rows)->map(fn (array $row): array => [
                $row['employee_id'],
                $row['employee'],
                $row['action'],
                $row['before'],
                $row['after'],
            ])->all(),
        );

        $this->info($this->option('apply')
            ? 'Ajustes aplicados y planilla de empleados afectados recalculada.'
            : 'Vista previa únicamente. Agrega --apply para ejecutar el ajuste.');

        return self::SUCCESS;
    },
)->purpose('Aplica ajustes puntuales de Priscila, Dereck y Edwin para la segunda quincena de julio 2026.');

Artisan::command(
    'payroll:apply-august-second-half-corrections {--period=7 : ID del período de planilla} {--apply : Aplica el ajuste; sin esta opción solo muestra vista previa}',
    function (AugustSecondHalfPayrollCorrectionsService $service): int {
        $period = PayrollPeriod::query()->find((int) $this->option('period'));

        if (! $period) {
            $this->error('Debes indicar un período válido con --period=ID.');

            return self::FAILURE;
        }

        try {
            $rows = $this->option('apply')
                ? $service->apply($period)
                : $service->preview($period);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Período: {$period->name} ({$period->id})");
        $this->table(
            ['ID', 'Empleado', 'Acción', 'Antes', 'Después'],
            collect($rows)->map(fn (array $row): array => [
                $row['employee_id'],
                $row['employee'],
                $row['action'],
                $row['before'],
                $row['after'],
            ])->all(),
        );

        $this->info($this->option('apply')
            ? 'Ajustes aplicados y planilla de empleados afectados recalculada.'
            : 'Vista previa únicamente. Agrega --apply para ejecutar el ajuste.');

        return self::SUCCESS;
    },
)->purpose('Aplica ajustes puntuales de Victor, Marco, Bradarick y Delmark para la segunda quincena de agosto 2026.');

Artisan::command(
    'payroll:apply-september-first-half-corrections {--period=8 : ID del período de planilla} {--apply : Aplica el ajuste; sin esta opción solo muestra vista previa}',
    function (SeptemberFirstHalfPayrollCorrectionsService $service, TimeParserService $parser): int {
        $period = PayrollPeriod::query()->find((int) $this->option('period'));

        if (! $period) {
            $this->error('Debes indicar un período válido con --period=ID.');

            return self::FAILURE;
        }

        try {
            $result = $this->option('apply')
                ? $service->apply($period)
                : $service->preview($period);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Período: {$period->name} ({$period->id})");
        $this->table(
            ['ID', 'Empleado', 'Acción', 'Antes', 'Después'],
            collect($result['actions'])->map(fn (array $row): array => [
                $row['employee_id'],
                $row['employee'],
                $row['action'],
                $row['before'],
                $row['after'],
            ])->all(),
        );

        if ($result['outside_saturday_entries'] !== []) {
            $this->warn('Registros activos del sábado 5 fuera de la lista indicada:');
            $this->table(
                ['ID', 'Empleado', 'Campaña', 'Horas'],
                collect($result['outside_saturday_entries'])->map(fn (array $row): array => [
                    $row['employee_id'],
                    $row['employee'],
                    $row['campaign'],
                    $parser->secondsToHourMinute((int) $row['seconds']),
                ])->all(),
            );
        }

        $this->info($this->option('apply')
            ? 'Ajustes aplicados y planilla de empleados afectados recalculada.'
            : 'Vista previa únicamente. Agrega --apply para ejecutar el ajuste.');

        return self::SUCCESS;
    },
)->purpose('Aplica ajustes puntuales de sábado 5, Ashley y administrativos para 26 agosto - 10 septiembre 2026.');

Artisan::command(
    'payroll:apply-employee-schedule-transition {--period= : ID del período de planilla} {--employee=Elalf Shamir Dominguez Pineda : Nombre exacto o prefijo del empleado} {--rotative-start=2026-06-11 : Primera fecha bajo jornada rotativa} {--rotative-end=2026-06-13 : Última fecha bajo jornada rotativa} {--diurnal-start=2026-06-14 : Primera fecha bajo jornada diurna} {--apply : Aplica la transición; sin esta opción solo muestra vista previa}',
    function (EmployeeScheduleTransitionService $service): int {
        $period = PayrollPeriod::query()->find((int) $this->option('period'));

        if (! $period) {
            $this->error('Debes indicar un período válido con --period=ID.');

            return self::FAILURE;
        }

        try {
            $row = $this->option('apply')
                ? $service->apply(
                    $period,
                    (string) $this->option('employee'),
                    Carbon::parse($this->option('rotative-start')),
                    Carbon::parse($this->option('rotative-end')),
                    Carbon::parse($this->option('diurnal-start')),
                )
                : $service->preview(
                    $period,
                    (string) $this->option('employee'),
                    Carbon::parse($this->option('rotative-start')),
                    Carbon::parse($this->option('rotative-end')),
                    Carbon::parse($this->option('diurnal-start')),
                );
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->table(
            ['Período', 'Empleado', 'Rotativa desde', 'Rotativa hasta', 'Diurna desde', 'Jornada actual previa', 'Plantilla actual previa'],
            [[
                "{$row['period']} ({$row['period_id']})",
                "{$row['employee']} ({$row['employee_id']})",
                $row['rotative_start'],
                $row['rotative_end'],
                $row['diurnal_start'],
                $row['current_schedule'],
                $row['current_template'],
            ]],
        );

        $this->info($this->option('apply')
            ? 'Transición aplicada y período recalculado preservando información manual.'
            : 'Vista previa únicamente. Agrega --apply para ejecutar la transición.');

        return self::SUCCESS;
    },
)->purpose('Aplica una transición de jornada por fechas para un empleado y recalcula preservando información manual.');

Artisan::command(
    'payroll:apply-period-corrections {--period= : ID del período de planilla} {--apply : Aplica las correcciones; sin esta opción solo muestra una vista previa}',
    function (RotatingScheduleCorrectionService $service): int {
        $periodId = (int) $this->option('period');
        $period = PayrollPeriod::query()->find($periodId);

        if (! $period) {
            $this->error('Debes indicar un período válido con --period=ID.');

            return self::FAILURE;
        }

        if ($period->status === 'cerrado') {
            $this->error('El período está cerrado y no será modificado.');

            return self::FAILURE;
        }

        try {
            $rows = $service->preview($period);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Período: {$period->name} ({$period->id})");
        $this->table(
            ['ID', 'Empleado', 'Inicio ciclo', 'Revisiones', 'Revisadas que se preservarán'],
            collect($rows)->map(fn (array $row): array => [
                $row['employee_id'],
                $row['name'],
                $row['anchor_date'],
                $row['reviews'],
                $row['reviewed'],
            ])->all(),
        );

        if (! $this->option('apply')) {
            $this->warn('Vista previa únicamente. Agrega --apply para ejecutar la corrección.');

            return self::SUCCESS;
        }

        try {
            $service->apply($period);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Correcciones aplicadas: jornada rotativa y distribución flexible de horas extra del período.');

        return self::SUCCESS;
    },
)->purpose('Aplica la jornada rotativa y la distribución flexible de horas extra preservando revisiones existentes.');

Artisan::command(
    'payroll:apply-palmetto-36h-schedules {--period= : ID del período de planilla} {--apply : Aplica la corrección; sin esta opción solo muestra una vista previa} {--skip-uninferred : Aplica solo empleados con día de 8 horas inferido y deja pendientes los no inferidos}',
    function (PalmettoDebtCollectionsScheduleCorrectionService $service): int {
        $periodId = (int) $this->option('period');
        $period = PayrollPeriod::query()->find($periodId);

        if (! $period) {
            $this->error('Debes indicar un período válido con --period=ID.');

            return self::FAILURE;
        }

        if ($period->status === 'cerrado') {
            $this->error('El período está cerrado y no será modificado.');

            return self::FAILURE;
        }

        try {
            $rows = $service->preview($period);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Período: {$period->name} ({$period->id})");
        $this->table(
            ['ID', 'Empleado', 'Plantilla actual', 'Día 8h inferido', 'Plantilla nueva', 'Revisiones', 'Revisadas que se preservarán'],
            collect($rows)->map(fn (array $row): array => [
                $row['employee_id'],
                $row['name'],
                $row['current_template'],
                $row['eight_hour_weekday'],
                $row['template'],
                $row['reviews'],
                $row['reviewed'],
            ])->all(),
        );

        if (! $this->option('apply')) {
            $this->warn('Vista previa únicamente. Agrega --apply para ejecutar la corrección.');

            return self::SUCCESS;
        }

        try {
            $service->apply($period, (bool) $this->option('skip-uninferred'));
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Corrección aplicada: plantillas 36h PALMETTO / DEBT COLLECTIONS y recálculo preservando información manual.');

        return self::SUCCESS;
    },
)->purpose('Asigna plantillas 36h variables a PALMETTO / DEBT COLLECTIONS preservando revisiones existentes.');
