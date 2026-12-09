<?php

use App\Exceptions\ContractMismatch;
use App\Exceptions\MissingContractContext;
use App\Exceptions\StaleRecord;
use App\Models\Account;
use App\Models\Contract;
use App\Rules\SameContract;
use App\Support\ContractContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

beforeEach(function () {
    $this->a = Contract::factory()->create(['name' => 'Contract A']);
    $this->b = Contract::factory()->create(['name' => 'Contract B']);
    $this->accountA = inContract($this->a, fn () => Account::factory()->create(['name' => 'Shared name']));
    $this->accountB = inContract($this->b, fn () => Account::factory()->create(['name' => 'Shared name']));
});

describe('two contracts', function () {
    it('reads only its own contract', function () {
        inContract($this->a, function () {
            expect(Account::pluck('id')->all())->toBe([$this->accountA->id])
                ->and(Account::find($this->accountB->id))->toBeNull();
        });
    });

    it('cannot find another contract’s record by id', function () {
        inContract($this->a, fn () => Account::findOrFail($this->accountB->id));
    })->throws(ModelNotFoundException::class);

    it('cannot update another contract’s record', function () {
        $foreign = $this->accountB;
        inContract($this->a, fn () => $foreign->update(['name' => 'Hijacked']));
    })->throws(ContractMismatch::class);

    it('cannot delete another contract’s record', function () {
        $foreign = $this->accountB;
        inContract($this->a, fn () => $foreign->delete());
    })->throws(ContractMismatch::class);

    it('cannot increment another contract’s record (increment runs unscoped)', function () {
        $foreign = $this->accountB;
        inContract($this->a, fn () => $foreign->increment('parent_id'));
    })->throws(ContractMismatch::class);

    it('cannot create a record in another contract', function () {
        inContract($this->a, fn () => Account::factory()->create(['contract_id' => $this->b->id]));
    })->throws(ContractMismatch::class);

    it('ignores contract_id in mass assignment', function () {
        inContract($this->a, fn () => $this->accountA->update(['contract_id' => $this->b->id, 'name' => 'Renamed']));

        expect(DB::table('accounts')->where('id', $this->accountA->id)->value('contract_id'))->toBe($this->a->id);
    });

    it('refuses moving a record to another contract even when forced', function () {
        inContract($this->a, fn () => $this->accountA->forceFill(['contract_id' => $this->b->id])->save());
    })->throws(ContractMismatch::class);

    it('leaves the foreign record unchanged after refused writes', function () {
        $foreign = $this->accountB;
        try {
            inContract($this->a, fn () => $foreign->update(['name' => 'Hijacked']));
        } catch (ContractMismatch) {
        }
        expect(DB::table('accounts')->where('id', $foreign->id)->value('name'))->toBe('Shared name');
    });

    it('cannot link a parent account from another contract (database refuses)', function () {
        $foreignId = $this->accountB->id;
        inContract($this->a, fn () => Account::factory()->create(['parent_id' => $foreignId]));
    })->throws(QueryException::class);

    it('rejects a parent from another contract in validation', function () {
        inContract($this->a, function () {
            $rule = ['parent_id' => [new SameContract(Account::class)]];

            expect(Validator::make(['parent_id' => $this->accountB->id], $rule)->fails())->toBeTrue()
                ->and(Validator::make(['parent_id' => $this->accountA->id], $rule)->passes())->toBeTrue();
        });
    });

    it('keeps orWhere inside the contract', function () {
        inContract($this->a, function () {
            $ids = Account::where('name', 'nothing')->orWhere('name', 'Shared name')->pluck('id')->all();
            expect($ids)->toBe([$this->accountA->id]);
        });
    });

    it('refuses fresh(), refresh() and refreshForUpdate() of another contract’s record', function (string $method) {
        $foreign = $this->accountB;
        inContract($this->a, fn () => $foreign->{$method}());
    })->with(['fresh', 'refresh', 'refreshForUpdate'])->throws(ContractMismatch::class);

    it('never loads the other contract’s latest data on a refused reload', function () {
        $stale = $this->accountB;
        inContract($this->b, fn () => Account::find($stale->id)->update(['name' => 'Newer secret']));

        try {
            inContract($this->a, fn () => $stale->refresh());
        } catch (ContractMismatch) {
        }

        expect($stale->name)->toBe('Shared name');
    });

    it('refuses Collection::fresh() of another contract’s records', function () {
        $foreign = inContract($this->b, fn () => Account::all());
        inContract($this->a, fn () => $foreign->fresh());
    })->throws(ContractMismatch::class);

    it('refuses quiet creates through a relationship, which would skip ownership and audit', function (string $method) {
        $contractB = $this->b;
        inContract($this->a, fn () => $contractB->accounts()->{$method}(['name' => 'Smuggled']));
    })->with(['createQuietly', 'forceCreateQuietly'])->throws(LogicException::class);

    it('refuses reloading after an unsaved key change (it would fetch another contract’s row)', function () {
        $models = inContract($this->a, fn () => Account::all());
        $models->first()->id = $this->accountB->id;

        inContract($this->a, fn () => $models->fresh());
    })->throws(ContractMismatch::class);

    it('refuses relationship touches, even through a variable', function () {
        inContract($this->a, function () {
            $children = $this->accountA->children();
            $children->touch();
        });
    })->throws(LogicException::class, 'Relationship bulk updates');

    it('refuses creates inside withoutEvents()', function () {
        inContract($this->a, fn () => Account::withoutEvents(fn () => Account::create(['name' => 'Silent'])));
    })->throws(LogicException::class);
});

describe('no contract context', function () {
    it('refuses reads', fn () => Account::query()->get())->throws(MissingContractContext::class);

    it('refuses finding by id', fn () => Account::find($this->accountA->id))->throws(MissingContractContext::class);

    it('refuses creates', fn () => Account::factory()->create())->throws(MissingContractContext::class);

    it('is cleared after run(), even when the callback fails', function () {
        try {
            inContract($this->a, fn () => throw new RuntimeException('boom'));
        } catch (RuntimeException) {
        }
        expect(app(ContractContext::class)->has())->toBeFalse();
    });
});

describe('audited writes', function () {
    it('refuses writes that skip model events', function (string $method, array $args) {
        inContract($this->a, fn () => $this->accountA->{$method}(...$args));
    })->with([
        'saveQuietly' => ['saveQuietly', []],
        'deleteQuietly' => ['deleteQuietly', []],
        'updateQuietly' => ['updateQuietly', [['name' => 'x']]],
        'saveOrIgnore' => ['saveOrIgnore', []],
        'incrementQuietly' => ['incrementQuietly', ['parent_id']],
    ])->throws(LogicException::class);

    it('refuses a write on a connection other than the audit connection', function () {
        config(['audit.drivers.database.connection' => 'audit_elsewhere']);
        inContract($this->a, fn () => $this->accountA->update(['name' => 'Split commit']));
    })->throws(LogicException::class, 'audit connection');

    it('refuses deleting a record with unsaved changes (the audit would record them as the before-image)', function () {
        inContract($this->a, function () {
            $this->accountA->name = 'Unsaved';
            $this->accountA->delete();
        });
    })->throws(LogicException::class, 'before deleting');

    it('refuses deleting a row that changed since it was loaded', function () {
        inContract($this->a, function () {
            $first = Account::find($this->accountA->id);
            $second = Account::find($this->accountA->id);

            $first->update(['name' => 'Renamed']);
            $second->delete();
        });
    })->throws(StaleRecord::class);

    it('refuses an update when the row changed since it was loaded', function () {
        inContract($this->a, function () {
            $first = Account::find($this->accountA->id);
            $second = Account::find($this->accountA->id);

            $first->update(['name' => 'First edit']);
            $second->update(['name' => 'Second edit']);
        });
    })->throws(StaleRecord::class);
});
