<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Sent to the super admins once when an account is locked after too many failed logins. */
class AccountLocked extends Mailable
{
    public function __construct(public User $user, public int $failures, public ?string $ip) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'KASU results: account locked after failed logins');
    }

    public function content(): Content
    {
        $e = fn ($v) => e((string) $v);

        return new Content(htmlString: '<p>The account <strong>'.$e($this->user->email).'</strong> ('.$e($this->user->name).') was locked for 30 minutes after '
            .$this->failures.' failed logins within 60 minutes.</p><p>Last attempt from IP '.$e($this->ip).' at '.$e(now()->toDateTimeString()).'.</p>'
            .'<p>If this was not the user, check the audit log and consider resetting their password.</p>');
    }
}
