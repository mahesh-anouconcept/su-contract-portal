<?php

namespace App\Enums;

/**
 * Every email the portal sends. Money, access and approval emails are required: they cannot be
 * switched off. The contract-less emails belong to no contract (named and tested as a list).
 */
enum EmailType: string
{
    case OrderConfirmation = 'order_confirmation';
    case ApprovalRequest = 'approval_request';
    case ApprovalResult = 'approval_result';
    case ApprovalPassedToStaff = 'approval_passed_to_staff';
    case Shipped = 'shipped';
    case InvoiceSent = 'invoice_sent';
    case CardReceipt = 'card_receipt';
    case Refund = 'refund';
    case OrderComment = 'order_comment';
    case ReturnRequested = 'return_requested';
    case ReturnDecision = 'return_decision';
    case ReturnReceived = 'return_received';
    case ReturnCompleted = 'return_completed';
    case Invitation = 'invitation';
    case AddressReminder = 'address_reminder';
    case PasswordReset = 'password_reset';
    case StaffInvitation = 'staff_invitation';
    case SystemAlert = 'system_alert';
    case SecurityAlert = 'security_alert';
    case AccountChanged = 'account_changed';

    public function label(): string
    {
        return match ($this) {
            self::OrderConfirmation => 'Order confirmation',
            self::ApprovalRequest => 'Approval request',
            self::ApprovalResult => 'Approval result (approved or rejected)',
            self::ApprovalPassedToStaff => 'Approval passed to Southern Uniforms (staff)',
            self::Shipped => 'Order shipped, with tracking',
            self::InvoiceSent => 'Invoice sent',
            self::CardReceipt => 'Card payment receipt',
            self::Refund => 'Refund',
            self::OrderComment => 'New comment on an order',
            self::ReturnRequested => 'Return requested',
            self::ReturnDecision => 'Return approved or rejected',
            self::ReturnReceived => 'Return received',
            self::ReturnCompleted => 'Return completed (refund or credit)',
            self::Invitation => 'Invitation to the portal',
            self::AddressReminder => 'Reminder to add a delivery address',
            self::PasswordReset => 'Password reset',
            self::StaffInvitation => 'Staff invitation',
            self::SystemAlert => 'System alert',
            self::SecurityAlert => 'Security alert (super admin)',
            self::AccountChanged => 'Sign-in details changed',
        };
    }

    /** Emails with no contract: sent to people or systems outside any one contract. */
    public function hasContract(): bool
    {
        return ! in_array($this, self::contractless(), true);
    }

    /** @return list<self> */
    public static function contractless(): array
    {
        return [self::PasswordReset, self::StaffInvitation, self::SystemAlert, self::SecurityAlert, self::AccountChanged];
    }

    /** Money, access and approval emails, and every contract-less email: never switched off. */
    public function required(): bool
    {
        return ! in_array($this, [self::OrderConfirmation, self::ApprovalResult, self::Shipped, self::OrderComment, self::ReturnRequested, self::ReturnDecision, self::ReturnReceived, self::AddressReminder], true);
    }

    /** Only these can be switched off per contract. */
    public function switchable(): bool
    {
        return ! $this->required();
    }

    /** @return list<self> */
    public static function switchableTypes(): array
    {
        return array_values(array_filter(self::cases(), fn (self $type): bool => $type->switchable()));
    }

    /** @return list<self> */
    public static function contractTypes(): array
    {
        return array_values(array_filter(self::cases(), fn (self $type): bool => $type->hasContract()));
    }
}
