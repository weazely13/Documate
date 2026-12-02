<?php

namespace App\Notifications;

use App\Models\TransactionApproval;
use App\Workflow\Documents\DocumentRegistry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A receipt to the signer's own email each time their signature is placed on a document,
 * so a signature they did not give is noticed right away. Signers can switch it off in Account settings.
 */
class SignatureGivenNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $approvalId) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $approval = TransactionApproval::with('workspace', 'role')->findOrFail($this->approvalId);
        $ws = $approval->workspace;

        $doc = DocumentRegistry::find($ws?->document_type)?->name() ?? 'a document';
        $student = $ws?->field_values['student_name'] ?? null;
        $code = $ws?->transaction_code;
        $as = $approval->role?->label ?? $approval->label;
        $when = ($approval->acted_at ?? now())->timezone(config('app.timezone'))->format('l, F j, Y \a\t g:i A');

        $mail = (new MailMessage)
            ->subject('You signed '.$doc.($code ? " ({$code})" : ''))
            ->greeting('Hello '.$notifiable->full_name.',')
            ->line('Your e-signature was just placed on a document in DocuMate.')
            ->line('**Document:** '.$doc.($code ? " ({$code})" : ''))
            ->when($student, fn ($m) => $m->line('**For:** '.$student))
            ->when($as, fn ($m) => $m->line('**Signed as:** '.$as))
            ->line('**Signed on:** '.$when)
            ->action('View what you signed', route('signatory.show', $approval->id))
            ->line('If you did not sign this document, change your password right away and contact the VPSD office.')
            ->line('You can turn these emails off under E-signature in your account settings.');

        return MailBranding::apply($mail);
    }
}
