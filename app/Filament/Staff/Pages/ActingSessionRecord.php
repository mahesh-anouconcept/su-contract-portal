<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Audit\ActivityLog;
use App\Auth\ActingSessions;
use App\Filament\Staff\Pages\Concerns\LivesInContract;
use App\Models\ActingSession;
use App\Models\Audit;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Livewire\Attributes\Locked;
use Override;

/**
 * One acting session (`?session=`), read only (Redesign R7): who acted for whom, why, and every row
 * written while they did. Found through ActingSessions on every request, so a session in a contract
 * the staff member may not see is a 404, and so is access taken away mid-session.
 */
class ActingSessionRecord extends Page
{
    use ChecksDeskAccess;
    use LivesInContract;

    protected static ?string $title = 'Acting session';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.staff.pages.acting-session-record';

    #[Locked]
    public ?int $sessionId = null;

    protected static function pathInContract(): string
    {
        return 'people/acting/{sessionId}';
    }

    public static function canAccess(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), PeopleDirectory::PERMISSION);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->sessionId = $this->addressedId('sessionId', 'session');
        $session = $this->session();
        abort_if($session === null, 404);
        $this->settleAddress($session->contract, ['sessionId' => $this->sessionId]);
    }

    public function hydrate(): void
    {
        abort_if($this->session() === null, 404);
    }

    public function getTitle(): string
    {
        $session = $this->session();

        return $session === null ? 'Acting session' : 'Acting session: '.$this->staffName($session).' as '.$this->personName($session);
    }

    public function getSubheading(): ?string
    {
        $session = $this->session();

        return $session === null ? null : $session->contract->name.' · '.$this->span($session).($session->ended_at === null ? ' · open' : ' · ended');
    }

    private function span(ActingSession $session): string
    {
        $sydney = fn ($at): string => $at->copy()->timezone('Australia/Sydney')->format('g:i a');

        return $session->started_at->copy()->timezone('Australia/Sydney')->format('d/m/Y').' '.$sydney($session->started_at)
            .($session->ended_at === null ? ' (open until '.$sydney($session->expires_at).')' : ' – '.$sydney($session->ended_at).' ('.($minutes = max(1, (int) round($session->started_at->diffInMinutes($session->ended_at)))).($minutes === 1 ? ' minute)' : ' minutes)'));
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function getViewData(): array
    {
        $session = $this->session() ?? abort(404);
        $sydney = fn ($at): string => $at->copy()->timezone('Australia/Sydney')->format('g:i a');

        return [
            'session' => $session,
            'staffName' => $this->staffName($session),
            'personName' => $this->personName($session),
            'roleName' => data_get($session, 'membership.role.name') ?? 'Main admin',
            'ended' => $session->ended_at !== null,
            'endReason' => $this->endReason($session),
            'lines' => app(ActingSessions::class)->timeline($session)->map(fn (Audit $row): array => $this->line($row, $session, $sydney))->all(),
            'personUrl' => PersonRecord::getUrl(['personId' => $session->membership_id]),
        ];
    }

    private function session(): ?ActingSession
    {
        return $this->sessionId === null ? null : app(ActingSessions::class)->find($this->sessionId);
    }

    private function staffName(ActingSession $session): string
    {
        return trim($session->staff->first_name.' '.$session->staff->last_name);
    }

    private function personName(ActingSession $session): string
    {
        return (string) (data_get($session, 'membership.user.name') ?? 'a person');
    }

    private function endReason(ActingSession $session): string
    {
        return match ($session->end_reason) {
            null => now()->greaterThanOrEqualTo($session->expires_at) ? 'Ended (expired)' : 'Still open',
            'staff_ended' => 'Ended by '.$this->staffName($session).' at '.$session->ended_at?->copy()->timezone('Australia/Sydney')->format('g:i a'),
            'expired' => 'Ended by the 30-minute limit',
            'staff_signed_out' => 'Ended when '.$this->staffName($session).' signed out',
            'permission_lost' => 'Ended: the staff member lost the permission',
            'access_lost' => 'Ended: the staff member lost access to the contract',
            default => 'Ended: the person’s account changed',
        };
    }

    /** @return array{time: string, icon: string, text: string, note: string|null, blocked: bool} */
    private function line(Audit $row, ActingSession $session, callable $sydney): array
    {
        $values = ActivityLog::masked((array) $row->new_values);

        return match ($row->event) {
            'acting_started' => ['icon' => 'shield', 'text' => $this->staffName($session).' started acting as '.$this->personName($session), 'note' => 'Fresh code checked · reason: '.($values['reason'] ?? ''), 'blocked' => false],
            'acting_ended' => ['icon' => 'x', 'text' => $this->endReason($session), 'note' => null, 'blocked' => false],
            'acting_blocked' => ['icon' => 'lock', 'text' => 'Tried: '.($values['what'] ?? 'a refused action'), 'note' => 'Blocked: not allowed while acting', 'blocked' => true],
            default => ['icon' => str_starts_with($row->event, 'created') ? 'bag' : 'send', 'text' => ActivityLog::eventLabel($row).' · '.ActivityLog::recordLabel($row), 'note' => null, 'blocked' => false],
        } + ['time' => $sydney($row->created_at)];
    }
}
