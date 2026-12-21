<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class LoginCodeMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly string $code) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Your GharKharcha code: {$this->code}");
    }

    public function content(): Content
    {
        $code = e($this->code);

        return new Content(htmlString: <<<HTML
            <div style="font-family: Arial, sans-serif; color: #11261F; max-width: 420px">
              <h2 style="color: #0E5A45; margin-bottom: 4px">GharKharcha</h2>
              <p>Enter this code in the app to sign in:</p>
              <p style="font-size: 32px; font-weight: bold; letter-spacing: 6px; margin: 16px 0">{$code}</p>
              <p style="color: #4F625A; font-size: 13px">
                The code works for 10 minutes. If you did not ask for it, ignore this email.
              </p>
            </div>
            HTML);
    }
}
