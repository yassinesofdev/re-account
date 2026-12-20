<?php

namespace App\Mail;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class CreditRequestMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $creditsUrl;

    public function __construct(public Organization $organization, public User $requester, public User $admin, public array $balance)
    {
        $this->creditsUrl = rtrim(config('app.frontend_url'), '/')."/orgs/{$organization->slug}/credits";
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->requester->name} is asking for more credits in {$this->organization->name}");
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.credit-request');
    }
}
