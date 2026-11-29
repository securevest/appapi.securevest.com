<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Security emails to admins: one-time codes and "your password changed" notices.
 */
class AdminSecurityMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param string[] $lines
     */
    public function __construct(
        public string $subjectLine,
        public array $lines,
        public ?string $code = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        $html = '<div style="font-family:Arial,sans-serif;max-width:520px;color:#171717">';
        $html .= '<p style="font-size:13px;letter-spacing:2px;text-transform:uppercase;color:#737373">SecureVest Admin</p>';

        if ($this->code !== null) {
            $html .= '<p style="font-size:32px;font-weight:bold;letter-spacing:8px;margin:24px 0">' . e($this->code) . '</p>';
        }

        foreach ($this->lines as $line) {
            $html .= '<p style="font-size:15px;line-height:1.5">' . e($line) . '</p>';
        }

        $html .= '</div>';

        return new Content(htmlString: $html);
    }
}