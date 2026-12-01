<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class OtpMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public $tries = 3;
    public $backoff = [10, 30, 60]; // retry after 10s, then 30s, then 60s

    public function __construct(
        public string $code,
        public string $purpose,
    ) {}

    public function build()
    {
        $subject = match ($this->purpose) {
            'email_verification' => 'Verify your email — SecureVest',
            'password_reset' => 'Reset your password — SecureVest',
            'email_change' => 'Confirm your new email — SecureVest',
            default => 'Your SecureVest verification code',
        };

        return $this->subject($subject)
            ->view('emails.otp')
            ->with(['code' => $this->code]);
    }
}
