<?php

namespace App\Support;

use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;

/**
 * Puts a notice under the bell at once. Filament's sendToDatabase() queues it, and the App has no queue worker
 * (QUEUE_CONNECTION=database), so queued notices never reached the bell (found 11 Dec 2026). Use this instead.
 */
final class Bell
{
    /** @param iterable<Model> $users */
    public static function send(Notification $notification, iterable $users): void
    {
        foreach ($users as $user) {
            $user->notifyNow($notification->toDatabase());
        }
    }
}
