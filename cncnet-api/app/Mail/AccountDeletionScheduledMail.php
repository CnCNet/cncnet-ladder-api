<?php

namespace App\Mail;

use Carbon\Carbon;
use Illuminate\Mail\Mailable;

class AccountDeletionScheduledMail extends Mailable
{
    public function __construct(public Carbon $scheduledFor)
    {
    }

    public function build()
    {
        return $this->subject('Your CnCNet Ladder account is scheduled for deletion')
            ->view('emails.account-deletion-scheduled');
    }
}
