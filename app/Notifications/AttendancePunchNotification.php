<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/** Database only: never transmits attendance, selfies or GPS to an external provider. */
final class AttendancePunchNotification extends Notification
{
    public function __construct(private readonly array $payload) {}
    public function via(object $notifiable): array { return ['database']; }
    public function toDatabase(object $notifiable): array { return $this->payload; }
}
