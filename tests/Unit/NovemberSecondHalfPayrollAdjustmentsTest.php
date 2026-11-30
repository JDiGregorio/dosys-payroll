<?php

namespace Tests\Unit;

use App\Models\DailyTimeReview;
use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Services\NovemberSecondHalfPayrollAdjustmentsService;
use Tests\TestCase;

class NovemberSecondHalfPayrollAdjustmentsTest extends TestCase
{
    public function test_confirmed_days_keep_their_expected_regular_and_overtime_hours(): void
    {
        $period = new PayrollPeriod([
            'starts_at' => '2026-11-11', 'ends_at' => '2026-11-25',
        ]);
        $period->id = 13;
        $service = new NovemberSecondHalfPayrollAdjustmentsService;

        foreach ([
            [33, '2026-11-11', 8, 1],
            [77, '2026-11-13', 11, 1],
            [77, '2026-11-16', 11, 1],
            [77, '2026-11-21', 11, 1],
        ] as [$employeeId, $date, $regular, $overtime]) {
            $employee = new Employee;
            $employee->id = $employeeId;
            $review = new DailyTimeReview([
                'date' => $date, 'verified_tracked_source' => 'period_13_supervised_time',
                'paid_time_not_tracked_seconds' => 5400,
            ]);
            $review->setRelation('payrollPeriod', $period);
            $service->adjustExpectation($review, $employee);

            $this->assertTrue($review->scheduled_work_day);
            $this->assertSame($regular * 3600, $review->expected_ordinary_seconds);
            $this->assertSame($overtime * 3600, $review->preassigned_overtime_seconds);
            $this->assertSame(($regular + $overtime) * 3600, $review->expected_paid_seconds);
            $this->assertSame(0, $review->paid_time_not_tracked_seconds);
        }
    }
}
