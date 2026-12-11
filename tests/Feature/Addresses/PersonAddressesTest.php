<?php

use App\Auth\ClientAccess;
use App\Auth\ClientPermissions as P;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\DeliveryRules;
use App\ContractEngine\PersonAddresses;
use App\Models\Account;
use App\Models\Audit;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\PersonAddress;
use App\Notifications\AddressReminder;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/** @return array<string, mixed> */
function addressInput(array $overrides = []): array
{
    return [
        'label' => 'Home', 'recipient' => 'Sam Wearer', 'line_one' => '12 Smith Street', 'line_two' => null,
        'suburb' => 'Parramatta', 'state' => 'NSW', 'postcode' => '2150', 'phone' => '0400 000 000',
        'instructions' => 'Leave at the door', 'is_default' => false, ...$overrides,
    ];
}

beforeEach(function () {
    Notification::fake();
    $this->w = clientWorld();
    // Branch admins may manage their team's addresses (the helper's role does not have it yet).
    $this->w['branchAdminRole']->forceFill(['permissions' => [...$this->w['branchAdminRole']->permissions, P::MANAGE_ADDRESSES]])->save();
    $this->addresses = app(PersonAddresses::class);
});

function addressesOf(Membership $person): array
{
    return PersonAddress::query()->where('membership_id', $person->id)->orderBy('id')->pluck('line_one')->all();
}

describe('a person’s own address', function () {
    it('is added by the person, becomes the default and is audited', function () {
        $user = actAs($this->w['eastUser']);
        $row = $this->addresses->save($user, null, addressInput(), $user);

        expect($row->is_default)->toBeTrue()
            ->and($row->contract_id)->toBe($this->w['contract']->id)
            ->and($this->addresses->hasAddress($user))->toBeTrue();

        $audit = Audit::query()->where('auditable_type', PersonAddress::class)->where('event', 'created')->first();
        expect($audit->new_values['line_one'])->toBe('12 Smith Street')
            ->and($audit->contract_id)->toBe($this->w['contract']->id);
    });

    it('keeps one default: a new default replaces the old one, and the database insists', function () {
        $user = actAs($this->w['eastUser']);
        $first = $this->addresses->save($user, null, addressInput(['label' => 'Home']), $user);
        $second = $this->addresses->save($user, null, addressInput(['label' => 'Work', 'line_one' => '1 Work Road', 'is_default' => true]), $user);

        expect($first->fresh()->is_default)->toBeFalse()
            ->and($second->fresh()->is_default)->toBeTrue()
            ->and(PersonAddress::query()->where('is_default', true)->count())->toBe(1);

        expect(fn () => DB::transaction(fn () => DB::table('person_addresses')->where('id', $first->id)->update(['is_default' => true])))->toThrow(QueryException::class);

        $this->addresses->makeDefault($first, $user);
        expect($first->fresh()->is_default)->toBeTrue()->and($second->fresh()->is_default)->toBeFalse();
    });

    it('promotes the oldest address when the default is deleted', function () {
        $user = actAs($this->w['eastUser']);
        $a = $this->addresses->save($user, null, addressInput(['line_one' => '1 A Street']), $user);
        $b = $this->addresses->save($user, null, addressInput(['line_one' => '2 B Street']), $user);
        $this->addresses->delete($a, $user);

        expect($b->fresh()->is_default)->toBeTrue()->and(addressesOf($user))->toBe(['2 B Street']);
        $this->addresses->delete($b, $user);
        expect($this->addresses->hasAddress($user))->toBeFalse();
    });

    it('allows up to five addresses', function () {
        $user = actAs($this->w['eastUser']);
        foreach (range(1, 5) as $n) {
            $this->addresses->save($user, null, addressInput(['line_one' => "{$n} Max Street"]), $user);
        }

        expect(fn () => $this->addresses->save($user, null, addressInput(), $user))->toThrow(ContractRulesRefused::class)
            ->and(PersonAddress::query()->count())->toBe(5);
    });

    it('records before and after values when it changes', function () {
        $user = actAs($this->w['eastUser']);
        $row = $this->addresses->save($user, null, addressInput(), $user);
        $this->addresses->save($user, $row, addressInput(['line_one' => '99 New Street']), $user);

        $audit = Audit::query()->where('auditable_type', PersonAddress::class)->where('event', 'updated')->first();
        expect($audit->old_values['line_one'])->toBe('12 Smith Street')->and($audit->new_values['line_one'])->toBe('99 New Street');
    });

    it('lets nobody but the person edit it when they have no admin permission', function () {
        $mine = $this->addresses->save($this->w['eastUser'], null, addressInput(), actAs($this->w['eastUser']));
        $peer = clientMember($this->w['east'], $this->w['userRole']);
        actAs($peer);

        expect(fn () => $this->addresses->save($this->w['eastUser'], $mine, addressInput(['line_one' => 'Hijacked']), $peer))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->addresses->delete($mine, $peer))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->addresses->makeDefault($mine, $peer))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->addresses->of($this->w['eastUser'], $peer))->toThrow(AuthorizationException::class)
            ->and($mine->fresh()->line_one)->toBe('12 Smith Street');
    });

    it('refuses changing an address through another person’s id', function () {
        $east = actAs($this->w['eastUser']);
        $theirs = $this->addresses->save($this->w['westUser'], null, addressInput(['line_one' => '5 West Road']), actAs($this->w['owner']));
        actAs($east);

        // Mine as the owner of the call, but the address is somebody else's.
        expect(fn () => $this->addresses->save($east, $theirs, addressInput(['line_one' => 'Stolen']), $east))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->addresses->delete($theirs, $east))->toThrow(AuthorizationException::class)
            ->and($theirs->fresh()->line_one)->toBe('5 West Road');
    });

    it('refuses a deactivated person and a person who is not the signed-in one', function () {
        $east = $this->w['eastUser'];
        actAs($this->w['westUser']);
        expect(fn () => $this->addresses->save($east, null, addressInput(), $east))->toThrow(AuthorizationException::class);

        actAs($east);
        $east->forceFill(['deactivated_at' => now()])->save();
        expect(fn () => $this->addresses->save($east, null, addressInput(), $east))->toThrow(AuthorizationException::class)
            ->and(PersonAddress::query()->count())->toBe(0);
    });
});

describe('admins above a person', function () {
    it('add and change addresses in their own branch only, below their level', function () {
        $admin = actAs($this->w['eastAdmin']);
        $row = $this->addresses->save($this->w['eastUser'], null, addressInput(), $admin);
        $this->addresses->save($this->w['eastUser'], $row, addressInput(['line_one' => '3 Changed Street']), $admin);
        expect($row->fresh()->line_one)->toBe('3 Changed Street')
            ->and($this->addresses->of($this->w['eastUser'], $admin))->toHaveCount(1);

        // Sideways (the other branch), and up (the main admin), are refused.
        $peer = $this->w['westUser'];
        expect(fn () => $this->addresses->save($peer, null, addressInput(), $admin))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->addresses->save($this->w['westAdmin'], null, addressInput(), $admin))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->addresses->save($this->w['owner'], null, addressInput(), $admin))->toThrow(AuthorizationException::class)
            ->and(PersonAddress::query()->count())->toBe(1);
    });

    it('need the permission, within the contract ceiling', function () {
        $admin = actAs($this->w['eastAdmin']);
        setCeiling($this->w['contract'], [P::ORDER_OWN, P::VIEW_PEOPLE]);

        expect(fn () => $this->addresses->save($this->w['eastUser'], null, addressInput(), $admin))->toThrow(AuthorizationException::class);

        setCeiling($this->w['contract'], P::all());
        $this->w['branchAdminRole']->forceFill(['permissions' => [P::ORDER_OWN, P::VIEW_PEOPLE]])->save();
        expect(fn () => $this->addresses->save($this->w['eastUser'], null, addressInput(), $admin))->toThrow(AuthorizationException::class)
            ->and($this->addresses->maySee($this->w['eastUser'], $admin))->toBeFalse();
    });

    it('can’t be deactivated people or someone who lost visibility', function () {
        $admin = actAs($this->w['eastAdmin']);
        $row = $this->addresses->save($this->w['eastUser'], null, addressInput(), $admin);
        $admin->forceFill(['deactivated_at' => now()])->save();

        expect(fn () => $this->addresses->save($this->w['eastUser'], $row, addressInput(['line_one' => 'x']), $admin))->toThrow(AuthorizationException::class);
    });

    it('can’t reach a person of another contract, by id or by creating', function () {
        $other = Contract::factory()->create();
        $stranger = inContract($other, function () {
            $role = ClientRole::factory()->create(['name' => 'User', 'level' => 10, 'permissions' => [P::ORDER_OWN]]);
            $account = Account::factory()->create();
            $person = clientMember($account, $role);
            $row = new PersonAddress;
            $row->forceFill(['membership_id' => $person->id, 'label' => 'Home', 'recipient' => 'S', 'line_one' => '1 Other Street', 'suburb' => 'Parramatta', 'state' => 'NSW', 'postcode' => '2150'])->save();

            return [$person, $row];
        });
        app(ContractContext::class)->set($this->w['contract']);
        $owner = actAs($this->w['owner']);

        expect(fn () => $this->addresses->save($stranger[0], null, addressInput(), $owner))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->addresses->save($stranger[0], $stranger[1], addressInput(['line_one' => 'x']), $owner))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->addresses->delete($stranger[1], $owner))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->addresses->makeDefault($stranger[1], $owner))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->addresses->of($stranger[0], $owner))->toThrow(AuthorizationException::class)
            ->and(PersonAddress::query()->count())->toBe(0)
            ->and(inContract($other, fn () => PersonAddress::query()->value('line_one')))->toBe('1 Other Street');
    });

    it('can’t attach an address to a membership of another contract at the database level', function () {
        $other = Contract::factory()->create();
        $stranger = inContract($other, fn () => clientMember(Account::factory()->create(), ClientRole::factory()->create(['name' => 'User', 'level' => 10, 'permissions' => [P::ORDER_OWN]])));
        app(ContractContext::class)->set($this->w['contract']);

        $row = new PersonAddress;
        $row->forceFill(['membership_id' => $stranger->id, 'label' => 'Home', 'recipient' => 'S', 'line_one' => '1 St', 'suburb' => 'Parramatta', 'state' => 'NSW', 'postcode' => '2150']);

        expect(fn () => DB::transaction(fn () => $row->save()))->toThrow(QueryException::class);
    });
});

describe('staff', function () {
    it('add and change any person’s address with the permission, and are refused without it', function () {
        $staff = signedIn(staffWith([PersonAddresses::STAFF_PERMISSION]));
        $row = $this->addresses->save($this->w['westUser'], null, addressInput(), $staff);
        expect($row->exists)->toBeTrue()
            ->and(Audit::query()->where('auditable_type', PersonAddress::class)->first()->user_type)->toBe('staff');

        $this->addresses->save($this->w['owner'], $row->fresh()->replicate(), addressInput(), $staff);
    })->throws(AuthorizationException::class);

    it('are refused by role, by missing permission and without MFA', function (array $permissions, bool $mfa) {
        $staff = signedIn($permissions === [] ? staffMember(mfa: $mfa) : staffWith($permissions, $mfa ? [] : ['app_authentication_secret' => null]));

        expect(fn () => $this->addresses->save($this->w['eastUser'], null, addressInput(), $staff))->toThrow(AuthorizationException::class)
            ->and(PersonAddress::query()->count())->toBe(0);
    })->with([
        'order desk role' => [[], true],
        'view only' => [[PersonAddresses::STAFF_VIEW_PERMISSION], true],
        'no MFA' => [[PersonAddresses::STAFF_PERMISSION], false],
    ]);

    it('can read addresses with the view permission', function () {
        $this->addresses->save($this->w['eastUser'], null, addressInput(), actAs($this->w['eastUser']));
        $staff = signedIn(staffWith([PersonAddresses::STAFF_VIEW_PERMISSION]));

        expect($this->addresses->of($this->w['eastUser'], $staff))->toHaveCount(1);
    });

    it('can’t change an address through another contract’s context', function () {
        $row = $this->addresses->save($this->w['eastUser'], null, addressInput(), actAs($this->w['eastUser']));
        app(ContractContext::class)->set(Contract::factory()->create());
        $staff = signedIn(staffWith([PersonAddresses::STAFF_PERMISSION]));

        expect(fn () => $this->addresses->save($this->w['eastUser'], $row, addressInput(['line_one' => 'x']), $staff))->toThrow(AuthorizationException::class);
    });
});

describe('what is checked and stored', function () {
    it('refuses bad input and changes nothing', function (array $bad, string $field) {
        $user = actAs($this->w['eastUser']);

        try {
            $this->addresses->save($user, null, addressInput($bad), $user);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $e) {
            expect($e->errors())->toHaveKey($field);
        }

        expect(PersonAddress::query()->count())->toBe(0)->and(Audit::query()->where('auditable_type', PersonAddress::class)->count())->toBe(0);
    })->with([
        'no street' => [['line_one' => ''], 'line_one'],
        'bad state' => [['state' => 'XX'], 'state'],
        'short postcode' => [['postcode' => '215'], 'postcode'],
        'postcode in another state' => [['postcode' => '3000'], 'postcode'],
        'letters in phone' => [['phone' => 'call me'], 'phone'],
        'too long' => [['instructions' => str_repeat('x', 201)], 'instructions'],
        'no recipient' => [['recipient' => ''], 'recipient'],
    ]);

    it('checks the suburb against G-NAF once it is loaded', function () {
        $this->artisan('gnaf:import', ['directory' => __DIR__.'/fixtures/gnaf'])->assertSuccessful();
        $user = actAs($this->w['eastUser']);

        expect(fn () => $this->addresses->save($user, null, addressInput(['suburb' => 'Atlantis']), $user))->toThrow(ValidationException::class);
        expect($this->addresses->save($user, null, addressInput(['suburb' => 'PARRAMATTA']), $user)->exists)->toBeTrue();
    });

    it('keeps a G-NAF id only if the fields still match it', function () {
        $this->artisan('gnaf:import', ['directory' => __DIR__.'/fixtures/gnaf'])->assertSuccessful();
        $user = actAs($this->w['eastUser']);

        $matching = $this->addresses->save($user, null, addressInput(['gnaf_pid' => 'GANSW1']), $user);
        $edited = $this->addresses->save($user, null, addressInput(['gnaf_pid' => 'GANSW1', 'line_one' => '13 Smith Street']), $user);
        $forged = $this->addresses->save($user, null, addressInput(['gnaf_pid' => 'NOPE']), $user);

        expect($matching->gnaf_pid)->toBe('GANSW1')->and($edited->gnaf_pid)->toBeNull()->and($forged->gnaf_pid)->toBeNull();
    });

    it('stores plain text and refuses mass assignment', function () {
        $user = actAs($this->w['eastUser']);
        $row = $this->addresses->save($user, null, addressInput(['instructions' => "Ring\x00 twice\x07", 'contract_id' => 999, 'membership_id' => 999]), $user);

        expect($row->instructions)->toBe('Ring twice')
            ->and($row->contract_id)->toBe($this->w['contract']->id)
            ->and($row->membership_id)->toBe($user->id)
            ->and(fn () => PersonAddress::query()->create(['line_one' => 'x']))->toThrow(MassAssignmentException::class);
    });
});

it('changes nothing when a write fails part way', function () {
    $user = actAs($this->w['eastUser']);
    $first = $this->addresses->save($user, null, addressInput(), $user);
    $audits = Audit::query()->count();

    PersonAddress::saving(fn (PersonAddress $row) => $row->line_one === '1 Boom Road' ? throw new RuntimeException('boom') : null);

    expect(fn () => $this->addresses->save($user, null, addressInput(['line_one' => '1 Boom Road', 'is_default' => true]), $user))->toThrow(RuntimeException::class);

    expect($first->fresh()->is_default)->toBeTrue()
        ->and(PersonAddress::query()->count())->toBe(1)
        ->and(Audit::query()->count())->toBe($audits);
});

describe('the prompt and ordering', function () {
    it('needs an address only while the live contract delivers to people', function () {
        $user = $this->w['eastUser'];
        expect($this->addresses->needsAddress($user))->toBeFalse();

        publishContractVersion(contractParts(['branch']));
        expect($this->addresses->needsAddress($user))->toBeFalse();

        publishContractVersion(contractParts(['person']));
        expect($this->addresses->needsAddress($user))->toBeTrue();

        $this->addresses->save($user, null, addressInput(), actAs($user));
        expect($this->addresses->needsAddress($user))->toBeFalse();
    });

    it('offers "needs address" without an address when people’s own addresses are allowed, and the address with one', function () {
        publishContractVersion(contractParts(['person']));
        $user = actAs($this->w['eastUser']);
        $rules = app(DeliveryRules::class);

        $needs = $rules->choicesFor($user);
        expect($needs)->toHaveCount(1)->and($needs[0]->needsAddress)->toBeTrue()
            ->and(fn () => $rules->resolve($user, 'person:new'))->toThrow(ContractRulesRefused::class);

        $row = $this->addresses->save($user, null, addressInput(), $user);
        $choices = $rules->choicesFor($user);
        expect($choices)->toHaveCount(1)->and($choices[0]->key)->toBe('person:'.$row->id)
            ->and($rules->resolve($user, 'person:'.$row->id)->address['line_one'])->toBe('12 Smith Street');
    });

    it('lets an admin above the wearer add the address at checkout, audited, and resolves to it', function () {
        publishContractVersion(contractParts(['person']));
        $this->w['branchAdminRole']->forceFill(['permissions' => [...$this->w['branchAdminRole']->permissions, P::ORDER_FOR_OTHERS]])->save();
        $admin = actAs($this->w['eastAdmin']);
        $rules = app(DeliveryRules::class);

        expect($rules->choicesFor($this->w['eastUser'])[0]->needsAddress)->toBeTrue();

        $choice = $rules->saveAddress($this->w['eastUser'], addressInput());

        expect($choice->needsAddress)->toBeFalse()->and($choice->address['line_one'])->toBe('12 Smith Street')
            ->and(addressesOf($this->w['eastUser']))->toBe(['12 Smith Street'])
            ->and($rules->choicesFor($this->w['eastUser'])[0]->key)->toBe($choice->key);

        $audit = Audit::query()->where('auditable_type', PersonAddress::class)->where('event', 'created')->first();
        expect($audit->user_id)->toBe($admin->user_id);

        expect(fn () => $rules->saveAddress($this->w['eastUser'], addressInput()))->toThrow(ContractRulesRefused::class);
    });

    it('still refuses ordering when the orderer may not edit the wearer’s address', function (Closure $setup) {
        publishContractVersion(contractParts(['person']));
        [$orderer, $wearer, $refusal] = $setup->call($this);
        actAs($orderer);
        $rules = app(DeliveryRules::class);

        expect(fn () => $rules->choicesFor($wearer))->toThrow($refusal)
            ->and(fn () => $rules->saveAddress($wearer, addressInput()))->toThrow($refusal);
        expect(PersonAddress::query()->count())->toBe(0);
    })->with([
        'no address permission' => function () {
            $this->w['branchAdminRole']->forceFill(['permissions' => [P::ORDER_FOR_OTHERS]])->save();

            return [$this->w['eastAdmin'], $this->w['eastUser'], new ContractRulesRefused('This person has no delivery address. Ask an admin to add one.')];
        },
        'a peer' => function () {
            $this->w['userRole']->forceFill(['permissions' => [P::ORDER_OWN, P::ORDER_FOR_OTHERS, P::MANAGE_ADDRESSES]])->save();

            return [clientMember($this->w['east'], $this->w['userRole']), $this->w['eastUser'], AuthorizationException::class];
        },
    ]);

    it('keeps the other choices when the orderer may not edit the wearer’s address', function () {
        publishContractVersion(contractParts(['branch', 'person']));
        giveAddress($this->w['east']);
        $this->w['branchAdminRole']->forceFill(['permissions' => [P::ORDER_FOR_OTHERS]])->save();
        actAs($this->w['eastAdmin']);

        $choices = app(DeliveryRules::class)->choicesFor($this->w['eastUser']);

        expect(array_map(fn ($choice) => $choice->key, $choices))->toBe(['branch:'.$this->w['east']->id]);
    });

    it('refuses a first address when the wearer got one in the meantime', function () {
        publishContractVersion(contractParts(['person']));
        $admin = actAs($this->w['eastAdmin']);
        $this->addresses->save($this->w['eastUser'], null, addressInput(), actAs($this->w['eastUser']));
        actAs($admin);

        expect(fn () => $this->addresses->save($this->w['eastUser'], null, addressInput(['line_one' => '1 Other Street']), $admin, firstOnly: true))
            ->toThrow(ContractRulesRefused::class)
            ->and(addressesOf($this->w['eastUser']))->toBe(['12 Smith Street']);
    });

    it('refuses a wearer from another contract', function () {
        publishContractVersion(contractParts(['person']));
        $foreign = inContract(Contract::factory()->create(), fn () => clientMember(Account::factory()->create(), null, mainAdmin: true));
        actAs($this->w['owner']);

        expect(fn () => app(DeliveryRules::class)->choicesFor($foreign))->toThrow(AuthorizationException::class)
            ->and(fn () => app(DeliveryRules::class)->saveAddress($foreign, addressInput()))->toThrow(AuthorizationException::class);
    });

    it('allows ordering without an address when the contract delivers to branches', function () {
        publishContractVersion(contractParts(['branch']));
        giveAddress($this->w['east']);
        $user = actAs($this->w['eastUser']);

        expect(app(DeliveryRules::class)->choicesFor($user))->toHaveCount(1);
    });

    it('never offers another person’s address key', function () {
        publishContractVersion(contractParts(['person']));
        $other = $this->addresses->save($this->w['westUser'], null, addressInput(['line_one' => '5 West Road']), actAs($this->w['westUser']));
        $user = actAs($this->w['eastUser']);
        $mine = $this->addresses->save($user, null, addressInput(), $user);

        expect(fn () => app(DeliveryRules::class)->resolve($user, 'person:'.$other->id))->toThrow(ContractRulesRefused::class);
        expect($mine->exists)->toBeTrue();
    });

    it('keeps the copy on an order unchanged after the address is edited', function () {
        publishContractVersion(contractParts(['person']));
        $user = actAs($this->w['eastUser']);
        $row = $this->addresses->save($user, null, addressInput(), $user);
        $copy = app(DeliveryRules::class)->resolve($user, 'person:'.$row->id)->toOrderAddress();

        $this->addresses->save($user, $row, addressInput(['line_one' => '99 Moved Street']), $user);

        expect($copy['line_one'])->toBe('12 Smith Street')
            ->and(app(DeliveryRules::class)->choicesFor($user)[0]->toOrderAddress()['line_one'])->toBe('99 Moved Street');
    });
});

describe('reminders', function () {
    it('go to people the admin can see who have no address, at most once a week', function () {
        $admin = actAs($this->w['owner']);
        $second = clientMember($this->w['east'], $this->w['userRole']);
        $this->addresses->save($this->w['westUser'], null, addressInput(), $admin);
        $invited = clientMember($this->w['east'], $this->w['userRole']);
        $invited->user->forceFill(['activated_at' => null])->save();

        expect($this->addresses->sendReminders($admin))->toBe(4);
        Notification::assertSentTo([$this->w['eastUser']->user, $this->w['eastAdmin']->user, $this->w['westAdmin']->user, $second->user], AddressReminder::class);
        Notification::assertNotSentTo($this->w['westUser']->user, AddressReminder::class);
        Notification::assertNotSentTo($invited->user, AddressReminder::class);

        expect($this->addresses->sendReminders($admin))->toBe(0);

        $this->travel(8)->days();
        expect($this->addresses->sendReminders($admin))->toBe(4);
    });

    it('only reach people below the sender, and need the permission', function () {
        $east = actAs($this->w['eastAdmin']);
        expect($this->addresses->sendReminders($east))->toBe(1);
        Notification::assertSentTo($this->w['eastUser']->user, AddressReminder::class);
        Notification::assertNotSentTo($this->w['westUser']->user, AddressReminder::class);

        $plain = actAs($this->w['eastUser']);
        expect(fn () => $this->addresses->sendReminders($plain))->toThrow(AuthorizationException::class);
    });
});

it('registers the client permission in the registry', function () {
    expect(P::all())->toContain(P::MANAGE_ADDRESSES)->and(app(ClientAccess::class)->can($this->w['owner'], P::MANAGE_ADDRESSES))->toBeTrue();
});
