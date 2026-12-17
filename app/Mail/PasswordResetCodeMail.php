<?php

namespace App\Mail;

use App\Models\PasswordResetCode;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

// رسالة رمز استعادة كلمة المرور. تمر عبر الطابور إن كان مفعّلاً (وإلا تُرسل مباشرة)،
// وحمولتها في جدول jobs مشفّرة (ShouldBeEncrypted) حتى لا يُخزَّن الرمز كنص صريح.
class PasswordResetCodeMail extends Mailable implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $code,
        public string $userName,
        public int $minutes = PasswordResetCode::CODE_TTL_MINUTES,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'رمز استعادة كلمة المرور – قطّة',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.password-reset-code',
            text: 'mail.password-reset-code-text',
        );
    }
}
