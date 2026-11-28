<?php

namespace BradTipper\EmailLog\Tests\Stubs;

use BradTipper\EmailLog\EmailContextProvider;
use SilverStripe\Dev\TestOnly;
use Symfony\Component\Mime\Email;

class ContextProvider implements EmailContextProvider, TestOnly
{
    public function getEmailContext(Email $email, array $data): array
    {
        return ['tenant' => 'acme'];
    }
}
