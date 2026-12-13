<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AmsNotificationMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $mailSubject;

    public string $bodyText;

    public string $category;

    public ?string $actionUrl;

    public function __construct(
        string $subject,
        string $bodyText,
        string $category = 'system',
        ?string $actionUrl = null
    ) {
        // Strip CR/LF to strictly prevent email header injection
        $this->mailSubject = trim((string) preg_replace('/[\r\n]+/', ' ', $subject));
        $this->bodyText = $bodyText;
        $this->category = $category;
        $this->actionUrl = $actionUrl;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->mailSubject !== '' ? $this->mailSubject : 'Emining Training Institute AMS Notification',
        );
    }

    public function content(): Content
    {
        $lines = [
            'Emining Training Institute — Academic Management System',
            str_repeat('-', 54),
            '',
            $this->bodyText,
        ];

        if ($this->actionUrl && str_starts_with($this->actionUrl, '/') && ! str_starts_with($this->actionUrl, '//')) {
            $appUrl = rtrim((string) config('app.frontend_url', config('app.url', 'http://localhost:5173')), '/');
            $lines[] = '';
            $lines[] = 'View in Portal: '.$appUrl.$this->actionUrl;
        }

        $lines[] = '';
        $lines[] = 'This is an automated institutional notification. Do not reply directly to this message.';

        return new Content(
            text: null,
            htmlString: nl2br(e(implode("\n", $lines))),
        );
    }
}
