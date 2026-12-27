<?php

namespace App\Mail;

use App\Services\Security\SecurityEvent;
use Illuminate\Mail\Mailable;

/**
 * Immediate alert for a RARE security event type (SecurityEvent::ALERT_TYPES).
 * Sent with Mail::sendNow by SecurityEvent::record, at most once per type per window.
 */
class SecurityAlertMail extends Mailable
{
    public function __construct(public array $data) {}

    public function build()
    {
        return $this->to(SecurityEvent::ALERT_RECIPIENT)
            ->from(SecurityEvent::ALERT_SENDER, 'Hyperlit Security')
            ->subject('[Hyperlit security] ' . $this->data['type'])
            ->view('emails.security-alert')
            ->text('emails.security-alert-text')
            ->with($this->data);
    }
}
