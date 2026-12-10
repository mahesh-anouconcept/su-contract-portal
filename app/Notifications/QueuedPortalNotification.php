<?php

namespace App\Notifications;

use App\Emails\EmailAudit;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A portal email sent from the queue, encrypted (so personal data never sits readable in jobs or failed_jobs), with retries and back-off. It is queued after the commit, so an email for a rolled-back change is never sent. When it finally fails, the
 * failure is audited and the super admin is alerted at once (the alert is never queued).
 */
abstract class QueuedPortalNotification extends PortalNotification implements ShouldBeEncrypted, ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 5;

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }

    public function failed(Throwable $exception): void
    {
        Log::error('A portal email failed to send.', [
            'email' => static::type()->value,
            'contract_id' => $this->contractId,
            'exception' => $exception::class,
        ]);

        try {
            EmailAudit::failed($this);
            SystemAlert::send('An email failed to send', [
                'Email: '.static::type()->label(),
                'Contract: '.($this->contractId ?? 'none'),
                'Check the failed jobs list.',
            ]);
        } catch (Throwable $alertFailure) {
            Log::critical('The email failure alert could not be sent.', ['exception' => $alertFailure::class]);
        }
    }
}
