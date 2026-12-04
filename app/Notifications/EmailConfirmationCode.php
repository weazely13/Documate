<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The 6-digit code that confirms an account's email address exists and is theirs. */
class EmailConfirmationCode extends Notification
{
    public function __construct(private string $code, private int $minutes) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('Your DocuMate email confirmation code: '.$this->code)
            ->greeting('Hello '.$notifiable->full_name.',')
            ->line('Enter this code in your DocuMate account settings to confirm that this email address is yours:')
            ->line('# '.$this->code)
            ->line("The code expires in {$this->minutes} minutes.")
            ->line('If you did not ask for this, you can ignore this email. Your account will not change.');

        return MailBranding::apply($mail);
    }
}
