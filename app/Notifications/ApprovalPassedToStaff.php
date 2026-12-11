<?php

namespace App\Notifications;

use App\Emails\EmailContent;
use App\Emails\EmailFormat;
use App\Enums\EmailType;

/**
 * To Southern Uniforms staff who may approve orders: an approval moved to them because no client
 * approver is left (the last one left or was deactivated). It links to the staff approvals page,
 * never the client portal. Triggered by task 11C.
 */
final class ApprovalPassedToStaff extends QueuedPortalNotification
{
    public function __construct(
        int $contractId,
        private string $reference,
        private int $totalCents,
        private string $url,
        bool $isTest = false,
    ) {
        parent::__construct($contractId, $isTest);
    }

    public static function type(): EmailType
    {
        return EmailType::ApprovalPassedToStaff;
    }

    protected function subject(): string
    {
        return "Approval passed to Southern Uniforms: order {$this->reference}";
    }

    protected function content(): EmailContent
    {
        return new EmailContent(
            'An approval has passed to Southern Uniforms',
            ["Order {$this->reference} needs approval, and the client has no approver left to give it. The step has moved to Southern Uniforms."],
            [['Total', EmailFormat::money($this->totalCents)]],
            'Review and decide',
            $this->url,
        );
    }
}
