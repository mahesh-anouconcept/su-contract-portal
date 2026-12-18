<?php

use App\Auth\ClientAccessRefused;
use App\Auth\ClientInvitations;
use App\Auth\Notifications\ClientInvited;
use App\Auth\PeopleCsvImport;
use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractVersions;
use App\Enums\AllowanceMode;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Models\Account;
use App\Models\Audit;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\ContractVersion;
use App\Models\Membership;
use App\Models\User;
use App\Models\UserInvitation;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

const HELD_STAFF = ['ViewAny:Contract', 'Update:Contract', 'Publish:Contract', 'ViewAny:ContractVersion', 'Create:Membership', 'ViewAny:Membership', 'ViewAny:Account', 'Update:Account', 'Create:Account'];

beforeEach(function () {
    Notification::fake();
    fakeBreachCheck();
    $this->contract = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    app(ContractContext::class)->set($this->contract);
    $this->head = Account::factory()->create(['name' => 'Head office']);
    $this->east = Account::factory()->create(['name' => 'East', 'parent_id' => $this->head->id]);
    $this->role = ClientRole::factory()->create(['name' => 'User', 'level' => 10]);
    $this->staff = signedIn(staffWith(HELD_STAFF));
    $this->invitations = app(ClientInvitations::class);
});

function heldAdmin(string $email = 'admin@example.test'): Membership
{
    return test()->invitations->inviteMainAdmin(test()->contract, 'Ada Admin', $email, test()->head->id, test()->staff);
}

function heldPerson(string $email = 'pat@example.test'): Membership
{
    return test()->invitations->inviteNewByStaff(test()->contract, 'Pat Person', $email, test()->east->id, test()->role->id, test()->staff, true);
}

function publishSetUp(): void
{
    completeContract(test()->staff);
    ensurePublishable();
    app(ContractPublisher::class)->publish(now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, test()->staff, app(ContractParts::class)->stateToken());
}

/** A version written through ContractVersions, which skips the publish checks, as an older release could have. */
function staleVersion(Closure $change): ContractVersion
{
    $first = ContractVersion::query()->orderBy('number')->firstOrFail();

    return app(ContractVersions::class)->publish($change($first->snapshot['parts']), $first->snapshot['windows'], now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, test()->staff);
}

function sentTo(string $email): int
{
    return Notification::sent(User::query()->where('email', $email)->firstOrFail(), ClientInvited::class)->count();
}

it('holds the main admin invitation while the contract has no published version', function () {
    $admin = heldAdmin();

    Notification::assertNothingSent();
    $held = UserInvitation::query()->held()->where('membership_id', $admin->id)->first();
    expect($held)->not->toBeNull()->and($held->held_until_publish)->toBeTrue()
        ->and(UserInvitation::query()->usable()->count())->toBe(0)
        ->and($this->invitations->holdsInvitations())->toBeTrue();
});

it('holds every kind of invitation made before the first publish', function () {
    heldAdmin();
    heldPerson();
    $this->invitations->sendByStaff($this->contract, heldPerson('lee@example.test')->id, $this->staff);

    Notification::assertNothingSent();
    expect(UserInvitation::query()->held()->count())->toBe(3);
});

it('holds CSV import rows, one held invitation per person, and sends nothing', function () {
    $csv = "name,email,account,role\nAnn Lee,ann@example.test,East,User\nBob Ray,bob@example.test,Head office,User\n";

    $result = app(PeopleCsvImport::class)->import($this->contract, $csv, true, $this->staff);

    expect($result['created'])->toBe(2)->and($result['held'])->toBe(2)->and($result['invited'])->toBe(0);
    Notification::assertNothingSent();
    expect(UserInvitation::query()->held()->count())->toBe(2);
});

it('cannot use a held link: no token is valid before release', function () {
    heldAdmin();
    $invitation = UserInvitation::query()->held()->firstOrFail();
    $hash = DB::table('user_invitations')->where('id', $invitation->id)->value('token_hash');

    // Nobody holds the token behind a held row's hash, and the lookup ignores held rows anyway.
    expect($this->invitations->current($hash))->toBeNull()
        ->and($this->invitations->accept($hash, 'a long and fresh passphrase'))->toBeFalse();
});

it('sends each held invitation exactly once after a successful publish, with working links', function () {
    $admin = heldAdmin();
    heldPerson();
    heldPerson('lee@example.test');
    $this->invitations->cancelHeld($this->contract, Membership::query()->where('user_id', User::query()->where('email', 'lee@example.test')->value('id'))->value('id'), $this->staff);

    publishSetUp();

    expect(sentTo('admin@example.test'))->toBe(1)->and(sentTo('pat@example.test'))->toBe(1)
        ->and(Notification::sent(User::query()->where('email', 'lee@example.test')->firstOrFail(), ClientInvited::class)->count())->toBe(0);
    expect(UserInvitation::query()->held()->count())->toBe(0);

    $url = null;
    Notification::assertSentTo(User::query()->find($admin->user_id), ClientInvited::class, function (ClientInvited $mail) use (&$url) {
        $url = $mail->url;

        return true;
    });
    auth('web')->logout();
    app(ContractContext::class)->clear();
    $this->get($url)->assertOk();
});

it('sends nothing when the publish is refused', function () {
    heldAdmin();
    heldPerson();

    expect(fn () => app(ContractPublisher::class)->publish(now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, $this->staff, app(ContractParts::class)->stateToken()))
        ->toThrow(ContractRulesRefused::class);

    Notification::assertNothingSent();
    expect(UserInvitation::query()->held()->count())->toBe(2);
});

it('sends nothing and keeps every invitation held when the publish transaction rolls back', function () {
    heldAdmin();
    heldPerson();
    completeContract($this->staff);

    try {
        DB::transaction(function () {
            app(ContractPublisher::class)->publish(now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, $this->staff, app(ContractParts::class)->stateToken());

            throw new RuntimeException('late failure');
        });
    } catch (RuntimeException) {
    }

    Notification::assertNothingSent();
    expect(UserInvitation::query()->held()->count())->toBe(2)->and(ContractVersion::query()->count())->toBe(0);
});

it('sends nothing more on a republish or a roll back', function () {
    heldAdmin();
    publishSetUp();
    expect(sentTo('admin@example.test'))->toBe(1);

    app(ContractPublisher::class)->publish(now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, $this->staff, app(ContractParts::class)->stateToken());

    expect(sentTo('admin@example.test'))->toBe(1);
});

it('sends invitations to an already published contract immediately, as before', function () {
    $w = clientWorld();
    $staff = signedIn(staffWith(HELD_STAFF));

    $m = app(ClientInvitations::class)->inviteNewByStaff($w['contract'], 'Live Person', 'live@example.test', $w['east']->id, $w['userRole']->id, $staff, true);

    Notification::assertSentTo(User::query()->find($m->user_id), ClientInvited::class);
    expect(UserInvitation::query()->held()->count())->toBe(0)->and(UserInvitation::query()->usable()->count())->toBe(1);
});

it('revokes the held invitation of a person who left or was deactivated, and sends them nothing', function () {
    $admin = heldAdmin();
    $pat = heldPerson();
    $pat->forceFill(['deactivated_at' => now()])->save();

    publishSetUp();

    expect(sentTo('admin@example.test'))->toBe(1)
        ->and(Notification::sent(User::query()->find($pat->user_id), ClientInvited::class)->count())->toBe(0)
        ->and(UserInvitation::query()->where('membership_id', $pat->id)->whereNotNull('revoked_at')->count())->toBe(1);
});

it('audits holding, cancelling and releasing an invitation', function () {
    $admin = heldAdmin();
    $pat = heldPerson();
    $this->invitations->cancelHeld($this->contract, $pat->id, $this->staff);
    publishSetUp();

    $rows = fn (int $membershipId) => Audit::query()->where('auditable_type', UserInvitation::class)
        ->whereIn('auditable_id', UserInvitation::query()->where('membership_id', $membershipId)->pluck('id'))->orderBy('id')->get();

    expect($rows($admin->id)->pluck('event')->all())->toBe(['created', 'updated'])
        ->and($rows($admin->id)->last()->old_values['held_until_publish'])->toBeTrue()
        ->and($rows($pat->id)->pluck('event')->all())->toBe(['created', 'updated'])
        ->and($rows($pat->id)->last()->new_values)->toHaveKey('revoked_at');
});

it('refuses cancelling a held invitation for staff who may not invite, or for another contract', function () {
    $pat = heldPerson();
    $other = Contract::factory()->create();
    $limited = signedIn(staffWith(['ViewAny:Contract']));

    expect(fn () => $this->invitations->cancelHeld($this->contract, $pat->id, $limited))->toThrow(AuthorizationException::class);

    signedIn($this->staff);
    expect(fn () => $this->invitations->cancelHeld($other, $pat->id, $this->staff))->toThrow(ClientAccessRefused::class)
        ->and(UserInvitation::query()->held()->count())->toBe(1);
});

describe('roll back and required blocks', function () {
    it('publishes a copy of an older version as a new one, leaves the old versions alone, and audits it', function () {
        publishSetUp();
        $first = ContractVersion::query()->firstOrFail();
        $before = $first->only(['number', 'snapshot', 'effective_from']);
        app(ContractPublisher::class)->publish(now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, $this->staff, app(ContractParts::class)->stateToken());
        $super = signedIn(staffWith([...HELD_STAFF, ContractVersions::ROLL_BACK_PERMISSION]));

        $new = app(ContractPublisher::class)->rollBack($first, now('Australia/Sydney')->toDateString(), $super);

        expect($new->number)->toBe(3)->and($new->snapshot)->toBe($first->snapshot)
            ->and($first->fresh()->only(['number', 'snapshot', 'effective_from']))->toEqual($before)
            ->and(ContractVersion::query()->count())->toBe(3);
        expect(Audit::query()->where('auditable_type', ContractVersion::class)->where('auditable_id', $new->id)->where('event', 'rolled_back')->exists())->toBeTrue();
    });

    it('refuses a roll back without the permission, and of another contract’s version', function () {
        publishSetUp();
        $first = ContractVersion::query()->firstOrFail();
        $without = signedIn(staffWith(HELD_STAFF));

        expect(fn () => app(ContractPublisher::class)->rollBack($first, now('Australia/Sydney')->toDateString(), $without))->toThrow(AuthorizationException::class);

        $rollBackOnly = signedIn(staffWith(['ViewAny:Contract', 'ViewAny:ContractVersion', ContractVersions::ROLL_BACK_PERMISSION]));
        expect(fn () => app(ContractPublisher::class)->rollBack($first, now('Australia/Sydney')->toDateString(), $rollBackOnly))->toThrow(AuthorizationException::class);
        expect(ContractVersion::query()->count())->toBe(1);

        $other = Contract::factory()->create();
        $foreign = inContract($other, fn () => publishContractVersion());
        $with = signedIn(staffWith([...HELD_STAFF, ContractVersions::ROLL_BACK_PERMISSION]));
        expect(fn () => app(ContractPublisher::class)->rollBack($foreign, now('Australia/Sydney')->toDateString(), $with))->toThrow(ContractRulesRefused::class);
    });

    it('refuses a roll back to a version whose approval rule no longer fits, with the publish refusal', function () {
        publishSetUp();
        $stale = staleVersion(function (array $parts): array {
            foreach ($parts['payments'] as $i => $block) {
                $parts['payments'][$i]['data']['payer_model'] = 'person';
            }
            foreach ($parts['ordering'] as $i => $block) {
                if ($block['type'] === 'approval') {
                    $parts['ordering'][$i]['data'] = ['mode' => 'over_allocation_only', 'expiry_days' => 14, 'over_allocation_approver' => 'su'];
                }
            }

            return $parts;
        });
        $count = ContractVersion::query()->count();
        $super = signedIn(staffWith([...HELD_STAFF, ContractVersions::ROLL_BACK_PERMISSION]));

        expect(fn () => app(ContractPublisher::class)->rollBack($stale, now('Australia/Sydney')->toDateString(), $super))
            ->toThrow(ContractRulesRefused::class, '“Only orders over the limit need approval” has no meaning')
            ->and(ContractVersion::query()->count())->toBe($count);
    });

    it('refuses a roll back to a version that carries a product no longer in the contract', function () {
        publishSetUp();
        $stale = staleVersion(function (array $parts): array {
            $parts['products_prices'][] = ['type' => 'decoration', 'key' => 'decoration_x', 'data' => [
                'decorations' => [['key' => 'k1', 'name' => 'Logo', 'position' => 'left_chest', 'method' => 'embroidery', 'artwork_ref' => null]],
                'applies' => [['product_id' => 987654, 'decoration' => 'Logo', 'mandatory' => false, 'price_cents' => 0]],
                'lead_time_days' => 0, 'no_change_of_mind_returns' => false, 'employer_always_pays' => false,
            ]];

            return $parts;
        });
        $count = ContractVersion::query()->count();
        $super = signedIn(staffWith([...HELD_STAFF, ContractVersions::ROLL_BACK_PERMISSION]));

        expect(fn () => app(ContractPublisher::class)->rollBack($stale, now('Australia/Sydney')->toDateString(), $super))
            ->toThrow(ContractRulesRefused::class, 'Decoration can only be set for products in this contract')
            ->and(ContractVersion::query()->count())->toBe($count);
    });

    it('releases held invitations after a successful roll back, once', function () {
        publishSetUp();
        $first = ContractVersion::query()->firstOrFail();
        // Simulate an invite left held after a publish (the lost-invite case): roll back must release it.
        $pat = heldPerson();
        UserInvitation::query()->where('membership_id', $pat->id)->update(['held_until_publish' => true]);
        Notification::fake();
        $super = signedIn(staffWith([...HELD_STAFF, ContractVersions::ROLL_BACK_PERMISSION]));

        app(ContractPublisher::class)->rollBack($first, now('Australia/Sydney')->toDateString(), $super);

        expect(UserInvitation::query()->held()->count())->toBe(0)->and(sentTo('pat@example.test'))->toBe(1);
    });

    it('marks required blocks and refuses removing a saved one on the server', function () {
        completeContract($this->staff);
        $registry = app(BlockRegistry::class);

        expect($registry->find(ContractPartName::Payments, 'who_pays')->isRequired())->toBeTrue()
            ->and($registry->find(ContractPartName::Payments, 'custom_fields')->isRequired())->toBeFalse()
            ->and(fn () => saveBuilderPart('payments', [], $this->staff))->toThrow(ContractRulesRefused::class, 'required');
    });
});

describe('invitations racing a publish', function () {
    it('sends at once for a contract that is already live, and holds then releases for a draft', function () {
        $draftHeld = heldPerson('draft@example.test');
        expect(UserInvitation::query()->held()->where('membership_id', $draftHeld->id)->count())->toBe(1)->and(sentTo('draft@example.test'))->toBe(0);

        publishSetUp();
        expect(UserInvitation::query()->held()->count())->toBe(0)->and(sentTo('draft@example.test'))->toBe(1);

        $live = heldPerson('live@example.test');
        expect(UserInvitation::query()->held()->where('membership_id', $live->id)->count())->toBe(0)
            ->and(UserInvitation::query()->usable()->where('membership_id', $live->id)->count())->toBe(1)
            ->and(sentTo('live@example.test'))->toBe(1);
    });
});
