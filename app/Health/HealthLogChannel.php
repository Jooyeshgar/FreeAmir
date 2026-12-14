<?php

namespace App\Health;

use Illuminate\Support\Facades\Log;
use Spatie\Health\Enums\Status;
use Spatie\Health\Notifications\CheckFailedNotification;

class HealthLogChannel
{
    public function send(object $notifiable, CheckFailedNotification $notification): void
    {
        foreach ($notification->results as $result) {
            $level = $result->status === Status::warning() ? 'warning' : 'error';

            Log::log($level, 'Health check {check}: {status}', [
                'check' => $result->check->getName(),
                'status' => $result->status->value,
                'message' => $result->getNotificationMessage(),
            ]);
        }
    }
}
