<?php

namespace App\Mail;

use App\Services\Security\SecurityEvent;
use Illuminate\Mail\Mailable;

/**
 * Daily security digest (php artisan security:events --digest). A quiet day still
 * sends — the mail arriving at all is the scheduler's liveness signal.
 */
class SecurityDigestMail extends Mailable
{
    public function __construct(public array $report) {}

    public function build()
    {
        $total = $this->report['total'];
        $subject = $total === 0
            ? '[Hyperlit security] digest — quiet'
            : "[Hyperlit security] digest — {$total} events";

        return $this->to(SecurityEvent::ALERT_RECIPIENT)
            ->from(SecurityEvent::ALERT_SENDER, 'Hyperlit Security')
            ->subject($subject)
            ->view('emails.security-digest')
            ->text('emails.security-digest-text')
            ->with($this->report);
    }
}
