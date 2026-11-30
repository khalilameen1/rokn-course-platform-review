<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class AdminPasswordChanged extends Notification
{
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('تم تغيير كلمة سر لوحة تحكم رُكن')
            ->greeting('تم تغيير كلمة سر حسابك في لوحة تحكم رُكن')
            ->line('لو أنت اللي غيّرتها، مفيش أي خطوة مطلوبة منك.')
            ->line('لو ما غيّرتهاش، تواصل فورًا مع مسؤول لوحة التحكم في رُكن.')
            ->salutation('فريق رُكن');
    }
}
