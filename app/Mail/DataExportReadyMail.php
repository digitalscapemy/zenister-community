<?php

namespace App\Mail;

use App\Models\DataExport;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells a person the copy of their data they asked for can be downloaded.
 * The link opens Settings, Profile: the download itself needs them to be
 * signed in, so a forwarded email gives nobody else the archive.
 */
class DataExportReadyMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public DataExport $export) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your '.config('app.name', 'Zenister').' data export is ready');
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.data-export-ready',
            with: [
                'name' => $this->export->user->name,
                'url' => route('profile.edit'),
                'expiresAt' => $this->export->expires_at?->format('j F Y'),
            ],
        );
    }
}
