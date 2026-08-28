<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class NewDeviceLoginMail extends Mailable implements \Illuminate\Contracts\Queue\ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public string $deviceModel,
        public string $platform,
        public string $ipAddress,
        public \Illuminate\Support\Carbon $loginAt,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'New sign-in to your SecureVest account');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.new-device-login');
    }
}