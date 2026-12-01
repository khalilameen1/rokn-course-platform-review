<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class AdminMfaReset extends Notification
{
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('تمت إعادة ضبط التحقق بخطوتين')
            ->line('تحتاج ربط تطبيق المصادقة من جديد عند دخول لوحة رُكن.')
            ->line('لو ما طلبتش التغيير، تواصل مع مسؤول لوحة التحكم.');
    }
}
