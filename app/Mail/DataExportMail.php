<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DataExportMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly string $json) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your GharKharcha data');
    }

    public function content(): Content
    {
        return new Content(htmlString: <<<'HTML'
            <div style="font-family: Arial, sans-serif; color: #11261F">
              <h2 style="color: #0E5A45">GharKharcha</h2>
              <p>Your household's data is attached as a JSON file.</p>
              <p style="color: #4F625A; font-size: 13px">If you did not ask for this, change your email password and contact us.</p>
            </div>
            HTML);
    }

    public function attachments(): array
    {
        return [
            Attachment::fromData(fn () => $this->json, 'gharkharcha-data.json')->withMime('application/json'),
        ];
    }
}
