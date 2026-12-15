<?php

namespace App\Emails;

use App\Auth\Notifications\ClientInvited;
use App\Auth\Notifications\StaffInvited;
use App\ContractEngine\ClientIdentity;
use App\Enums\EmailType;
use App\Models\Contract;
use App\Notifications\AccountChanged;
use App\Notifications\AddressReminder;
use App\Notifications\ApprovalPassedToStaff;
use App\Notifications\ApprovalRequest;
use App\Notifications\ApprovalResult;
use App\Notifications\CardReceipt;
use App\Notifications\InvoiceSent;
use App\Notifications\OrderCommentPosted;
use App\Notifications\OrderConfirmation;
use App\Notifications\OrderShipped;
use App\Notifications\PasswordReset;
use App\Notifications\PortalNotification;
use App\Notifications\Refund;
use App\Notifications\ReturnCompleted;
use App\Notifications\ReturnDecision;
use App\Notifications\ReturnReceived;
use App\Notifications\ReturnRequested;
use App\Notifications\SecurityAlert;
use App\Notifications\SystemAlert;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;

/** Each email with made-up data, for the staff "send a test to myself" button. Real data never goes in. */
final class SampleEmails
{
    public static function make(EmailType $type, ?Contract $contract): PortalNotification
    {
        $id = $contract?->getKey();
        // A real signed link to a page that shows "invalid": a sample must never open anything real.
        $url = URL::temporarySignedRoute('client-invitation.show', now()->addHour(), ['contract' => $id ?? 0, 'token' => 'sample']);
        $lines = [['name' => 'Sample polo shirt', 'quantity' => 2, 'total_cents' => 5000], ['name' => 'Sample work pants', 'quantity' => 1, 'total_cents' => 4500]];

        return match ($type) {
            EmailType::OrderConfirmation => new OrderConfirmation(self::need($id), 'SAMPLE-1001', $lines, 9500, '1 Sample Street, Sampletown NSW 2000', $url, true),
            EmailType::ApprovalRequest => new ApprovalRequest(self::need($id), 'Sample Buyer', 'SAMPLE-1001', $lines, 9500, $url, true),
            EmailType::ApprovalPassedToStaff => new ApprovalPassedToStaff(self::need($id), 'SAMPLE-1001', 9500, $url, true),
            EmailType::ApprovalResult => new ApprovalResult(self::need($id), 'SAMPLE-1001', true, $url, true),
            EmailType::Shipped => new OrderShipped(self::need($id), 'SAMPLE-1001', 'Sample Carrier', 'SAMPLE123', $url, true),
            EmailType::InvoiceSent => new InvoiceSent(self::need($id), 'INV-SAMPLE', 9500, now()->addDays(14), $url, true),
            EmailType::CardReceipt => new CardReceipt(self::need($id), 'SAMPLE-1001', 9500, now(), $url, true),
            EmailType::Refund => new Refund(self::need($id), 'SAMPLE-1001', 2500, $url, true),
            EmailType::OrderComment => new OrderCommentPosted(self::need($id), '#1001', 'Sample Person', 'Person and their admins', 'This is a sample comment.', $url, true),
            EmailType::ReturnRequested => new ReturnRequested(self::need($id), 'SAMPLE-1001', 'RMA-1001-1', $url, true),
            EmailType::ReturnDecision => new ReturnDecision(self::need($id), 'SAMPLE-1001', 'RMA-1001-1', true, $url, true),
            EmailType::ReturnReceived => new ReturnReceived(self::need($id), 'SAMPLE-1001', 'RMA-1001-1', $url, true),
            EmailType::ReturnCompleted => new ReturnCompleted(self::need($id), 'SAMPLE-1001', 'RMA-1001-1', 2500, 1, $url, true),
            EmailType::Invitation => new ClientInvited(self::need($id), $url, $contract === null ? 'Sample contract' : app(ClientIdentity::class)->legalName($contract), true),
            EmailType::AddressReminder => new AddressReminder(self::need($id), $url, true),
            EmailType::PasswordReset => new PasswordReset($url, true),
            EmailType::StaffInvitation => new StaffInvited($url, true),
            EmailType::SystemAlert => new SystemAlert('Sample alert', ['This is a test of the alert email.'], true),
            EmailType::SecurityAlert => new SecurityAlert('Sample alert', ['This is a test of the security alert email.'], true),
            EmailType::AccountChanged => new AccountChanged(['password'], true),
        };
    }

    private static function need(?int $contractId): int
    {
        return $contractId ?? throw new InvalidArgumentException('Choose a contract first.');
    }
}
