<?php

namespace Tests\Feature;

use App\Models\DailyTimeReview;
use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\PayrollResult;
use App\Models\ScheduleType;
use App\Services\PayrollCalculationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NovemberSecondHalfDeductionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['trackabi.provider' => 'direct', 'trackabi_direct.cutover_date' => '2026-09-26']);
    }

    public function test_denisha_eight_of_twelve_hours_deducts_regular_shortfall_without_paying_unworked_overtime(): void
    {
        $period = PayrollPeriod::query()->create([
            'id' => 13, 'name' => 'Segunda quincena de noviembre',
            'starts_at' => '2026-11-11', 'ends_at' => '2026-11-25', 'status' => 'en_revision',
        ]);
        $schedule = ScheduleType::query()->create([
            'name' => 'Rotativa', 'code' => 'rotativa', 'daily_hours' => 11,
            'weekly_hours' => 44, 'active' => true,
        ]);
        $employee = Employee::query()->create([
            'id' => 77, 'name' => 'Denisha Marissa Buckley Medina', 'active' => true,
            'schedule_type_id' => $schedule->id, 'daily_hours' => 11,
            'paid_hours_per_workday' => 12, 'ordinary_weekly_hours' => 44,
            'preassigned_overtime_weekly_hours' => 4,
            'salary_calculation_method' => 'semi_monthly_fixed_with_deductions',
            'monthly_salary' => 15000, 'daily_rate' => 500,
            'hourly_rate' => 60, 'overtime_hourly_rate' => 75,
        ]);
        $payroll = app(PayrollCalculationService::class);
        $payroll->regenerateEmployeeDailyReviews($period, $employee);

        foreach (['2026-11-13', '2026-11-16'] as $date) {
            $review = DailyTimeReview::query()->where('payroll_period_id', 13)
                ->where('employee_id', 77)->whereDate('date', $date)->sole();
            $review->update([
                'verified_tracked_seconds' => 8 * 3600,
                'verified_tracked_source' => 'period_13_supervised_time',
                'estimated_lost_seconds' => 4 * 3600,
                'unjustified_absence_seconds' => 4 * 3600,
                'status' => 'revisado_supervisor',
            ]);
        }
        $payroll->recalculateEmployeePreservingManual($period, $employee);

        foreach (['2026-11-13', '2026-11-16'] as $date) {
            $review = DailyTimeReview::query()->where('payroll_period_id', 13)
                ->where('employee_id', 77)->whereDate('date', $date)->sole();
            $this->assertSame(12 * 3600, (int) $review->expected_paid_seconds);
            $this->assertSame(8 * 3600, (int) $review->payable_seconds);
            $this->assertSame(-4 * 3600, (int) $review->difference_seconds);
            $this->assertSame(0, (int) $review->possible_overtime_seconds);
        }

        $result = PayrollResult::query()->where('payroll_period_id', 13)
            ->where('employee_id', 77)->sole();
        $this->assertSame(6 * 3600, (int) $result->regular_lost_seconds);
        $this->assertGreaterThan(0, (float) $result->regular_lost_amount);

        $before = (float) $result->worked_salary_amount;
        DailyTimeReview::query()->where('payroll_period_id', 13)
            ->where('employee_id', 77)->whereDate('date', '2026-11-13')
            ->sole()->update(['justified_absence_seconds' => 3600]);
        $payroll->recalculateEmployeePreservingManual($period, $employee);
        $this->assertSame(5 * 3600, (int) $result->fresh()->regular_lost_seconds);
        $this->assertGreaterThan($before, (float) $result->fresh()->worked_salary_amount);
    }
}
