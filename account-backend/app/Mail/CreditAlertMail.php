<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class CreditAlertMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $recipientName,
        public ?string $orgName,
        public int $threshold,
        public float $balance,
        public string $resetsAt,
        public string $creditsUrl,
    ) {}

    public function envelope(): Envelope
    {
        $who = $this->orgName ? "{$this->orgName} has" : "You've";

        return new Envelope(subject: $this->threshold >= 100
            ? "{$who} used all of this month's credits"
            : "{$who} used {$this->threshold}% of this month's credits");
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.credit-alert');
    }
}
