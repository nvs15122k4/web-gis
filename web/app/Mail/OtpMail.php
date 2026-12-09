<?php

namespace App\Mail;

use App\Models\PendingRegistration;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class OtpMail extends Mailable
{
    public function __construct(public readonly string $code, public readonly string $name) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Mã xác nhận đăng ký WebGIS Sông Hậu');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.otp-html', text: 'emails.otp', with: ['code' => $this->code, 'name' => $this->name, 'minutes' => PendingRegistration::TTL_MINUTES]);
    }
}
