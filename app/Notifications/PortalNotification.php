<?php

namespace App\Notifications;

use App\Emails\ContractEmails;
use App\Emails\EmailBrand;
use App\Emails\EmailContent;
use App\Enums\ContractStatus;
use App\Enums\EmailType;
use App\Exceptions\MissingContractContext;
use App\Models\Contract;
use App\Support\ContractContext;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use LogicException;

/**
 * The rules every portal email follows:
 * - a contract email carries its contract id and is refused without one (or if the contract is
 *   missing or archived); a contract-less email (EmailType::contractless()) carries none;
 * - an email its contract switched off is not sent (required emails ignore the switch);
 * - the brand and every record are read inside the contract's context, then the context is restored;
 * - links are signed (EmailContent checks), and only the recipient's own data is passed in.
 *
 * This class is not queued: SystemAlert sends at once. Everything else extends QueuedPortalNotification.
 */
abstract class PortalNotification extends Notification
{
    /** @param  bool  $isTest  A staff "send a test to myself" email: sample data, ignores the switch. */
    public function __construct(public ?int $contractId = null, public bool $isTest = false)
    {
        $type = static::type();

        if ($type->hasContract() && $contractId === null) {
            throw new MissingContractContext("The {$type->label()} email needs a contract.");
        }

        if (! $type->hasContract() && $contractId !== null) {
            throw new LogicException("The {$type->label()} email has no contract.");
        }
    }

    abstract public static function type(): EmailType;

    abstract protected function subject(): string;

    abstract protected function content(): EmailContent;

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        $contract = $this->contract();

        if ($contract !== null && ! $this->isTest && ! app(ContractEmails::class)->isEnabled($contract, static::type())) {
            return [];
        }

        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $contract = $this->contract();
        $build = fn (): MailMessage => (new MailMessage)
            ->subject(($this->isTest ? '[Test] ' : '').$this->subject())
            ->view(
                ['emails.notification', 'emails.notification-text'],
                ['brand' => EmailBrand::for($contract), 'content' => $this->content()],
            );

        return $contract === null ? $build() : app(ContractContext::class)->run($contract, $build);
    }

    /** The email's contract, or null for a contract-less email. Refused if it is missing or archived. */
    protected function contract(): ?Contract
    {
        if ($this->contractId === null) {
            return null;
        }

        $contract = Contract::query()->find($this->contractId);

        if ($contract === null || $contract->status === ContractStatus::Archived) {
            throw new MissingContractContext("Email refused: contract [{$this->contractId}] is missing or archived.");
        }

        return $contract;
    }
}
