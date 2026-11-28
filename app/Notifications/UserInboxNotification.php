<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class UserInboxNotification extends Notification
{
    /** @param array<string, mixed> $payload */
    public function __construct(public array $payload, string $notificationId)
    {
        $this->id = $notificationId;
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return $this->payload;
    }
}
