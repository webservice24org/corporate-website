<?php

declare(strict_types=1);

namespace Tests\Feature\ERP;

use App\Services\Attendance\AttendanceDayFinalizer;
use Tests\Support\ERP\LeaveCancellationTestCase;

final class LeaveCancellationFutureApplicationTest extends LeaveCancellationTestCase
{
    protected function sourceDate(): string { return '2099-10-01'; }

    protected function policyEnd(): string { return '2099-12-31'; }

    public function test_future_cancellation_explicitly_defers_finalizer_and_releases_balance(): void
    {
        $pending = $this->action($this->proposal(), 'submit', $this->maker);
        $approved = $this->action($pending, 'approve', $this->cancellationReviewer);
        $this->mock(AttendanceDayFinalizer::class, function ($mock): void { $mock->shouldNotReceive('finalizeEmployee'); });
        $posted = $this->action($approved, 'post', $this->maker);
        $this->assertSame('posted', $posted['state']);
        $this->assertDatabaseMissing('attendance_records', ['employee_id' => $this->employee->getKey(), 'attendance_date' => '2099-10-01']);
        $this->assertDatabaseHas('employee_leave_balances', ['employee_id' => $this->employee->getKey(), 'year' => 2099, 'used_days' => 0]);
    }
}
