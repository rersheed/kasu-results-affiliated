<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Sent to the super admins when the daily backup (or its clean-up) fails. */
class BackupFailed extends Mailable
{
    public function __construct(public string $what, public string $error) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'KASU results: backup failed');
    }

    public function content(): Content
    {
        return new Content(htmlString: '<p>The '.e($this->what).' failed at '.e(now()->toDateTimeString()).'.</p><pre>'.e($this->error).'</pre>'
            .'<p>Check the server, then run <code>php artisan backup:run</code> by hand.</p>');
    }
}
