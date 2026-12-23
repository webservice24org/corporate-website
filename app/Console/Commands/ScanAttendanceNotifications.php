<?php

namespace App\Console\Commands;

use App\Services\Attendance\AttendanceNotifications;
use App\Services\Notifications\BusinessNotificationProcessor;
use Illuminate\Console\Command;

final class ScanAttendanceNotifications extends Command
{
    protected $signature='attendance:scan-notifications {--queue-only : Do not send pending deliveries}';
    protected $description='Queue eligible attendance reminders and review results using existing notification settings';
    public function handle(AttendanceNotifications $notifications,BusinessNotificationProcessor $processor): int
    {
        $this->info('Attendance deliveries queued: '.$notifications->scan());
        if (!$this->option('queue-only')) $this->info('Attendance deliveries processed: '.$processor->process(25,'attendance_event'));
        return self::SUCCESS;
    }
}
