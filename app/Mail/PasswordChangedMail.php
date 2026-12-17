<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

// تنبيه قصير بعد تغيير كلمة المرور. يمر عبر الطابور إن كان مفعّلاً، وإلا يُرسل مباشرة.
class PasswordChangedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $userName,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'تغيّرت كلمة مرورك – قطّة',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.password-changed',
            text: 'mail.password-changed-text',
        );
    }
}
