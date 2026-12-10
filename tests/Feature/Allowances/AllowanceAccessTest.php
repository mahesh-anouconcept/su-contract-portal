<?php

use App\Allowances\AllowanceRefused;
use App\Allowances\AllowanceRequests;
use App\Allowances\Allowances;
use App\Auth\ClientAccessRefused;
use App\Models\AllowanceAccount;
use App\Models\AllowanceAdjustmentRequest;
use App\Models\AllowanceEntry;
use App\Models\Audit;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

beforeEach(function () {
    $this->w = clientWorld();
    $this->tops = allowanceGroup('Tops');
    $this->person = $this->w['eastUser'];
    $this->allowances = app(Allowances::class);
    $this->requests = app(AllowanceRequests::class);
    foreach (['eastUser', 'westUser', 'eastAdmin'] as $who) {
        $this->allowances->start($this->w[$who]);
    }
    $this->admin = allowanceAdmin($this->w);
    $this->adjuster = staffWith(['Adjust:Allowance']);
    $this->setUp = staffWith(['Update:Contract']);
});

describe('adjust', function () {
    it('lets staff with Adjust:Allowance post an adjustment with a reason and who asked, audited', function () {
        $entry = $this->allowances->adjust($this->person, $this->tops->id, 2, 'Extra shifts', 'Site manager Sam', null, signedIn($this->adjuster));

        expect($entry->only(['type', 'quantity', 'reason', 'requested_by', 'actor_staff_id']))->toBe(['type' => 'adjust', 'quantity' => 2, 'reason' => 'Extra shifts', 'requested_by' => 'Site manager Sam', 'actor_staff_id' => $this->adjuster->id])
            ->and(figures($this->person, $this->tops))->toBe([5, 0, 0])
            ->and(Audit::query()->where('auditable_type', AllowanceEntry::class)->where('auditable_id', $entry->id)->sole()->user_id)->toBe($this->adjuster->id);
    });

    it('refuses everyone else, and changes nothing', function () {
        $noMfa = staffMember(mfa: false, roles: [roleWith(['Adjust:Allowance'])->name]);
        $deactivated = staffWith(['Adjust:Allowance'], ['deactivated_at' => now()]);
        $before = allowanceData();

        foreach ([$this->setUp, $noMfa, $deactivated] as $who) {
            signedIn($who);
            expect(fn () => $this->allowances->adjust($this->person, $this->tops->id, 2, 'Extra shifts', 'Sam', null, $who))->toThrow(AuthorizationException::class);
        }

        signedIn($this->setUp); // signed in as someone else than the actor named
        expect(fn () => $this->allowances->adjust($this->person, $this->tops->id, 2, 'Extra shifts', 'Sam', null, $this->adjuster))->toThrow(AuthorizationException::class)
            ->and(allowanceData())->toBe($before);
    });

    it('validates the change', function (int $quantity, string $reason, string $requestedBy, ?string $until, string $message) {
        signedIn($this->adjuster);

        expect(fn () => $this->allowances->adjust($this->person, $this->tops->id, $quantity, $reason, $requestedBy, $until === null ? null : CarbonImmutable::parse($until), $this->adjuster))
            ->toThrow(AllowanceRefused::class, $message);
    })->with([
        'zero' => [0, 'Reason', 'Sam', null, 'between 1 and 999'],
        'no reason' => [1, ' ', 'Sam', null, 'Give a reason'],
        'nobody asked' => [1, 'Reason', ' ', null, 'who asked'],
        'below zero' => [-4, 'Reason', 'Sam', null, 'at most 3'],
        'end date on a decrease' => [-1, 'Reason', 'Sam', '2099-01-01', 'Only an increase'],
        'end date in the past' => [1, 'Reason', 'Sam', '2000-01-01', 'after today'],
    ]);

    it('cannot adjust another contract’s person', function () {
        $other = clientWorld();
        allowanceGroup('Theirs');
        app(Allowances::class)->start($other['eastUser']);
        app(ContractContext::class)->set($this->w['contract']);
        signedIn($this->adjuster);
        $before = allowanceData();

        expect(fn () => $this->allowances->adjust($other['eastUser'], $this->tops->id, 2, 'Extra', 'Sam', null, $this->adjuster))->toThrow(ModelNotFoundException::class)
            ->and(allowanceData())->toBe($before);
    });
});

describe('adjustment requests', function () {
    it('lets a client admin request a change for someone below them in their branch', function () {
        actAs($this->admin);
        $request = $this->requests->request($this->person, $this->tops->id, 2, 'Starts night shifts', null, $this->admin);

        expect($request->only(['membership_id', 'quantity', 'status', 'requested_by_membership_id']))->toBe(['membership_id' => $this->person->id, 'quantity' => 2, 'status' => 'pending', 'requested_by_membership_id' => $this->admin->id])
            ->and(figures($this->person, $this->tops))->toBe([3, 0, 0]); // a request changes no balance
    });

    it('refuses a peer, a higher level, another branch, themselves, and people without the permission', function () {
        $before = allowanceData();
        actAs($this->admin);

        foreach ([$this->w['eastAdmin'], $this->w['owner'], $this->w['westUser']] as $target) {
            expect(fn () => $this->requests->request($target, $this->tops->id, 1, 'More please', null, $this->admin))->toThrow(AuthorizationException::class);
        }

        expect(fn () => $this->requests->request($this->admin, $this->tops->id, 1, 'More for me', null, $this->admin))->toThrow(ClientAccessRefused::class);

        actAs($this->w['eastAdmin']); // a branch admin without "Request allowance changes"
        expect(fn () => $this->requests->request($this->person, $this->tops->id, 1, 'More please', null, $this->w['eastAdmin']))->toThrow(AuthorizationException::class);

        actAs($this->person);
        expect(fn () => $this->requests->request($this->person, $this->tops->id, 1, 'More please', null, $this->person))->toThrow(ClientAccessRefused::class)
            ->and(allowanceData())->toBe($before);
    });

    it('lets staff approve a request once, posting the adjustment', function () {
        actAs($this->admin);
        $request = $this->requests->request($this->person, $this->tops->id, 2, 'Starts night shifts', null, $this->admin);
        auth('web')->logout();
        $entry = $this->requests->approve($request, signedIn($this->adjuster), 'Agreed with HR');

        expect($entry->adjustment_request_id)->toBe($request->id)
            ->and($entry->requested_by)->toContain('Client request #'.$request->id)
            ->and($request->fresh()->only(['status', 'decided_by_staff_id', 'decision_note']))->toBe(['status' => 'approved', 'decided_by_staff_id' => $this->adjuster->id, 'decision_note' => 'Agreed with HR'])
            ->and(figures($this->person, $this->tops))->toBe([5, 0, 0])
            ->and(fn () => $this->requests->approve($request, $this->adjuster))->toThrow(AllowanceRefused::class, 'already been decided')
            ->and(fn () => $this->requests->decline($request, $this->adjuster, 'Too late'))->toThrow(AllowanceRefused::class, 'already been decided');
    });

    it('lets staff decline with a reason', function () {
        actAs($this->admin);
        $request = $this->requests->request($this->person, $this->tops->id, 2, 'Starts night shifts', null, $this->admin);
        signedIn($this->adjuster);

        expect(fn () => $this->requests->decline($request, $this->adjuster, ''))->toThrow(AllowanceRefused::class, 'Say why');
        $this->requests->decline($request, $this->adjuster, 'Not in the contract');
        expect($request->fresh()->status)->toBe('declined')->and(figures($this->person, $this->tops))->toBe([3, 0, 0]);
    });

    it('refuses approval by staff without Adjust:Allowance, and changes nothing', function () {
        actAs($this->admin);
        $request = $this->requests->request($this->person, $this->tops->id, 2, 'Starts night shifts', null, $this->admin);
        $before = allowanceData();
        signedIn($this->setUp);

        expect(fn () => $this->requests->approve($request, $this->setUp))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->requests->decline($request, $this->setUp, 'No'))->toThrow(AuthorizationException::class)
            ->and(allowanceData())->toBe($before);
    });

    it('refuses an increase applied to a paid order when it is a decrease', function () {
        actAs($this->admin);

        expect(fn () => $this->requests->request($this->person, $this->tops->id, -1, 'Wrong size', 7, $this->admin))->toThrow(AllowanceRefused::class, 'Only an increase');
    });
});

describe('two contracts', function () {
    beforeEach(function () {
        $this->b = clientWorld();
        $this->theirGroup = allowanceGroup('Their tops');
        app(Allowances::class)->start($this->b['eastUser']);
        $theirAdmin = allowanceAdmin($this->b);
        actAs($theirAdmin);
        $this->theirRequest = app(AllowanceRequests::class)->request($this->b['eastUser'], $this->theirGroup->id, 1, 'Theirs', null, $theirAdmin);
        auth('web')->logout();
        app(ContractContext::class)->set($this->w['contract']);
    });

    it('cannot read another contract’s accounts, entries or requests by id', function () {
        expect(AllowanceAccount::query()->where('membership_id', $this->b['eastUser']->id)->exists())->toBeFalse()
            ->and(AllowanceEntry::query()->whereIn('id', inContract($this->b['contract'], fn () => AllowanceEntry::query()->pluck('id')))->exists())->toBeFalse()
            ->and(AllowanceAdjustmentRequest::query()->find($this->theirRequest->id))->toBeNull()
            ->and(fn () => $this->allowances->lockAccounts([inContract($this->b['contract'], fn () => allowanceAccount($this->b['eastUser'], $this->theirGroup)->id)]))->toThrow(ModelNotFoundException::class);
    });

    it('shows nothing of another contract in a balance asked for by id', function () {
        $theirs = inContract($this->b['contract'], fn () => allowanceAccount($this->b['eastUser'], $this->theirGroup)->id);

        expect($this->allowances->balances([$theirs])[$theirs]->available)->toBe(0);
    });

    it('cannot approve or decline another contract’s request', function () {
        signedIn($this->adjuster);
        $before = allowanceData();

        expect(fn () => $this->requests->approve($this->theirRequest, $this->adjuster))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $this->requests->decline($this->theirRequest, $this->adjuster, 'No'))->toThrow(ModelNotFoundException::class)
            ->and(allowanceData())->toBe($before);
    });

    it('cannot request for another contract’s person, or for another contract’s group', function () {
        actAs($this->admin);

        expect(fn () => $this->requests->request($this->b['eastUser'], $this->tops->id, 1, 'More', null, $this->admin))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->requests->request($this->person, $this->theirGroup->id, 1, 'More', null, $this->admin))->toThrow(AllowanceRefused::class, 'this contract’s allowance groups');
    });

    it('cannot adjust in another contract’s group', function () {
        signedIn($this->adjuster);

        expect(fn () => $this->allowances->adjust($this->person, $this->theirGroup->id, 1, 'More', 'Sam', null, $this->adjuster))->toThrow(AllowanceRefused::class, 'no allowance in that group');
    });
});
