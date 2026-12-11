<?php

namespace App\Notifications;

use App\Emails\EmailContent;
use App\Enums\EmailType;

/** To the buyer: a return was requested for their order (by them, a client admin or Southern Uniforms). The contract can switch it off. Task 16B. */
final class ReturnRequested extends QueuedPortalNotification
{
    public function __construct(
        int $contractId,
        private string $reference,
        private string $rma,
        private string $url,
        bool $isTest = false,
    ) {
        parent::__construct($contractId, $isTest);
    }

    public static function type(): EmailType
    {
        return EmailType::ReturnRequested;
    }

    protected function subject(): string
    {
        return "Return {$this->rma} requested";
    }

    protected function content(): EmailContent
    {
        return new EmailContent(
            'We have your return request',
            ["A return was requested for order {$this->reference}. Southern Uniforms will review it and email you the result. Keep the items until you hear from us."],
            [['Return number', $this->rma]],
            'View your returns',
            $this->url,
        );
    }
}
