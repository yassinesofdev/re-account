<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Sent to the OLD address when an account's email changes (security notice). */
class EmailChangedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $user, public string $oldEmail, public string $newEmail) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your RE-Account email was changed');
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.email-changed');
    }
}
