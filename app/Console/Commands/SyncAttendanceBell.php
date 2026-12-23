<?php

namespace App\Console\Commands;

use App\Services\Notifications\AttendanceBellSync;
use Illuminate\Console\Command;

final class SyncAttendanceBell extends Command
{
    protected $signature='attendance:sync-bell {--limit=250 : Maximum new events per source}';
    protected $description='Create in-app attendance alerts from saved self and mapped device punches';
    public function handle(AttendanceBellSync $sync): int
    {
        $result=$sync->scan((int)$this->option('limit'));
        $this->info('Self alerts: '.$result['self'].'; device alerts: '.$result['device'].'; failed: '.$result['failed']);
        return $result['failed']?self::FAILURE:self::SUCCESS;
    }
}
