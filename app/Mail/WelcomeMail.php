<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Sent once, after a person's email address is verified: the three steps
 * to a first scheduled post and where to get help. Uses the Zenister mail
 * theme (resources/views/vendor/mail).
 */
class WelcomeMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public User $user) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Welcome to '.config('app.name', 'Zenister'));
    }

    public function content(): Content
    {
        $support = config('site.contact.support');

        return new Content(
            markdown: 'mail.welcome',
            with: [
                'name' => $this->user->name,
                'planUrl' => route('plan.current'),
                // A placeholder address is left out rather than printed.
                'support' => is_string($support) && ! str_ends_with($support, '@example.com') ? $support : null,
            ],
        );
    }
}
