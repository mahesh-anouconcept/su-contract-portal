<?php

namespace App\Emails;

use App\Auth\ClientAccess;
use App\Auth\PanelAccess;
use App\Enums\EmailType;
use App\Models\Contract;
use App\Models\ContractEmailSetting;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Lunar\Admin\Models\Staff;

/**
 * Which emails a contract has switched off. Required emails (money, access, approval) and
 * contract-less emails are always on and cannot be switched. Only staff holding
 * `View:ContractEmailsPage` change a switch; a client main admin only reads them.
 */
final class ContractEmails
{
    public const STAFF_PERMISSION = 'View:ContractEmailsPage';

    public function __construct(private readonly ContractContext $context) {}

    public function isEnabled(Contract $contract, EmailType $type): bool
    {
        if (! $type->switchable()) {
            return true;
        }

        return $this->context->run($contract, fn (): bool => ContractEmailSetting::query()
            ->where('email_key', $type->value)->value('enabled') ?? true);
    }

    /**
     * Every contract email and whether it is on, in the enum's order.
     *
     * @return array<string, bool> email key => on
     */
    public function states(Contract $contract): array
    {
        $states = [];
        foreach (EmailType::contractTypes() as $type) {
            $states[$type->value] = $this->isEnabled($contract, $type);
        }

        return $states;
    }

    public function staffMayChange(mixed $actor): bool
    {
        return $actor instanceof Staff
            && PanelAccess::isActiveStaffWithMfa($actor)
            && $actor->can(self::STAFF_PERMISSION);
    }

    /** Staff who may change switches, and an active client main admin (read only), may look. */
    public function mayView(mixed $actor): bool
    {
        if ($actor instanceof Staff) {
            return $this->staffMayChange($actor);
        }

        $membership = app(ClientAccess::class)->current();

        return $membership !== null && $membership->isActive() && $membership->is_main_admin;
    }

    /**
     * @throws AuthorizationException when the actor may not, or the email cannot be switched off
     */
    public function set(Contract $contract, EmailType $type, bool $enabled, mixed $actor): void
    {
        if (! $this->staffMayChange($actor)) {
            throw new AuthorizationException('You are not allowed to change email settings.');
        }

        if (! $type->switchable()) {
            throw new AuthorizationException("The {$type->label()} email is required and cannot be switched off.");
        }

        $this->context->run($contract, function () use ($type, $enabled): void {
            $setting = ContractEmailSetting::query()->firstOrNew(['email_key' => $type->value]);
            $setting->enabled = $enabled;

            if (! $setting->exists || $setting->isDirty()) {
                $setting->save();
            }
        });
    }

    /** Sends staff a sample of one email, with made-up data, to their own address only. */
    public function sendTest(?Contract $contract, EmailType $type, mixed $actor): void
    {
        if (! $this->staffMayChange($actor)) {
            throw new AuthorizationException('You are not allowed to send test emails.');
        }

        $actor->notify(SampleEmails::make($type, $contract));
    }
}
