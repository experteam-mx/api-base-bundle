<?php

namespace Experteam\ApiBaseBundle\Service\SupervisorFatalAlert;

interface SupervisorFatalAlertInterface
{
    /**
     * @param array<string, string> $eventData
     * @return bool True when the email was accepted.
     */
    public function sendEmail(array $eventData): bool;
}
