<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** A report or alert for admins; the HTML is built by AdminAlerts. */
class AdminAlertMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $alertSubject, public string $body) {}

    public function build(): self
    {
        return $this->subject('SecureVest: ' . $this->alertSubject)->html($this->body);
    }
}
