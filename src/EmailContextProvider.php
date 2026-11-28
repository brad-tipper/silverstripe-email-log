<?php

namespace BradTipper\EmailLog;

use Symfony\Component\Mime\Email;

/**
 * Adds custom data to every entry. Register classes in `EmailLogger.context_providers`.
 */
interface EmailContextProvider
{
    /**
     * @param array $data data gathered so far
     * @return array merged over `$data`
     */
    public function getEmailContext(Email $email, array $data): array;
}
