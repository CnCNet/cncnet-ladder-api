<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

class AccountAnonymizedMail extends Mailable
{
    public function build()
    {
        return $this->subject('Your CnCNet Ladder account has been deleted')
            ->view('emails.account-anonymized');
    }
}
