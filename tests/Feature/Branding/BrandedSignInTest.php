<?php

use App\Auth\StaffRoles;
use App\Branding\ContractBranding;
use App\Branding\SignInBrand;
use App\Enums\ContractStatus;
use App\Filament\Auth\Login;
use App\Filament\Staff\Pages\ContractEditor;
use App\Models\Account;
use App\Models\Audit;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\User;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Filament\Support\Colors\Color;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Storage::fake('local');
    $this->world = clientWorld();
    $this->a = $this->world['contract'];
    $this->b = Contract::factory()->create(['name' => 'Bravo Co']);
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    publishClientIdentity($this->a, 'Alpha Uniforms');
    $this->b->forceFill(['client_name' => 'Bravo Uniforms'])->save();
    $this->staff = signedIn(staffWith([ContractBranding::PERMISSION, ContractBranding::VIEW_PERMISSION]));
    $this->service = app(ContractBranding::class);
    $this->service->save($this->a, ['brand_primary' => '#1F3A8A'], UploadedFile::fake()->image('logo.png', 60, 30), $this->staff);
    $this->service->save($this->b, ['brand_primary' => '#7F1D1D'], UploadedFile::fake()->image('logo.png', 90, 45), $this->staff);
    $this->a = $this->service->rotateEntryKey($this->a, $this->staff);
    $this->b = $this->service->rotateEntryKey($this->b, $this->staff);
    $this->bravoMember = inContract($this->b, fn () => clientMember(Account::factory()->create(), ClientRole::factory()->create(['level' => 10])));
    auth('staff')->logout();
    app(ContractContext::class)->clear();
    usePanel('portal');
});

function signInLink(Contract $contract): string
{
    return SignInBrand::signInUrl($contract);
}

function logoLink(Contract $contract): string
{
    return URL::signedRoute('brand.signin-logo', ['entryKey' => $contract->entry_key]);
}

describe('the branded sign-in address', function () {
    it('shows the contract’s brand from a signed link, and never another contract’s', function () {
        $this->get(signInLink($this->a))->assertRedirect('/login');

        $page = $this->get('/login')->assertOk()->assertSee('Alpha Uniforms')->assertDontSee('Bravo Uniforms');
        expect($page->getContent())->toContain(Color::hex('#1F3A8A')[600])->not->toContain(Color::hex('#7F1D1D')[600])
            ->and($page->getContent())->toContain('/c/'.$this->a->entry_key.'/logo?')->not->toContain($this->b->entry_key);
    });

    it('never sets the contract context', function () {
        $this->get(signInLink($this->a));
        $this->get('/login')->assertOk();

        expect(app(ContractContext::class)->has())->toBeFalse();
    });

    it('shows the plain Southern Uniforms page for an unsigned, tampered, swapped, unknown or malformed address', function (string $kind) {
        $url = match ($kind) {
            'unsigned' => '/c/'.$this->a->entry_key.'/login',
            'tampered signature' => signInLink($this->a).'0',
            'key swapped under a valid signature' => str_replace($this->a->entry_key, $this->b->entry_key, signInLink($this->a)),
            'unknown key' => URL::signedRoute('brand.signin', ['entryKey' => str_repeat('a', 24)]),
            'malformed key' => URL::signedRoute('brand.signin', ['entryKey' => 'short']),
        };

        $this->get($url)->assertRedirect('/login');

        $this->get('/login')->assertOk()->assertSee('images/brand/logo.png')->assertDontSee('Alpha Uniforms')->assertDontSee('Bravo Uniforms');
    })->with(['unsigned', 'tampered signature', 'key swapped under a valid signature', 'unknown key', 'malformed key']);

    it('stops working for every old link when the key is rotated', function () {
        $old = signInLink($this->a);
        $oldLogo = logoLink($this->a);
        asStaff($this->staff, fn () => $this->service->rotateEntryKey($this->a, $this->staff));

        $this->get($old)->assertRedirect('/login');
        $this->get('/login')->assertDontSee('Alpha Uniforms');
        $this->get($oldLogo)->assertNotFound();
        $this->get(signInLink($this->a->fresh()))->assertRedirect('/login');
        $this->get('/login')->assertSee('Alpha Uniforms');
    });

    it('forgets an earlier contract when a bad address is visited', function () {
        $this->get(signInLink($this->a));
        $this->get('/c/'.$this->a->entry_key.'/login');
        $this->get('/login')->assertDontSee('Alpha Uniforms');
    });

    it('is plain once the contract has ended', function () {
        $this->get(signInLink($this->a));
        $this->a->forceFill(['status' => ContractStatus::Ended])->save();

        $this->get('/login')->assertDontSee('Alpha Uniforms');
    });
});

describe('the sign-in logo', function () {
    it('is served only with a valid signature and the current key, as an image', function () {
        $this->get(logoLink($this->a))->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');

        $logo = $this->get(logoLink($this->a));
        expect($logo->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; sandbox; frame-ancestors 'none'")
            ->and((string) $logo->headers->get('Cache-Control'))->toContain('max-age=300')->toContain('private');

        $this->get('/c/'.$this->a->entry_key.'/logo')->assertNotFound();
        $this->get(logoLink($this->a).'0')->assertNotFound();
        $this->get(str_replace($this->a->entry_key, $this->b->entry_key, logoLink($this->a)))->assertNotFound();
    });

    it('serves A’s logo only for A’s key', function () {
        $a = $this->get(logoLink($this->a))->getContent();
        $b = $this->get(logoLink($this->b))->getContent();

        expect($a)->toBe(Storage::disk('local')->get($this->a->brand_logo_path))->and($b)->toBe(Storage::disk('local')->get($this->b->brand_logo_path))
            ->and($a)->not->toBe($b);
    });

    it('is not served by contract id or to anyone without a key', function () {
        $this->get('/c/'.$this->a->id.'/logo')->assertNotFound();
        $this->get(URL::signedRoute('brand.signin-logo', ['entryKey' => 'x']))->assertNotFound();
    });
});

describe('who can sign in through an address', function () {
    beforeEach(function () {
        foreach ([$this->world['eastUser'], $this->bravoMember] as $member) {
            User::query()->whereKey($member->user_id)->first()->forceFill(['password' => 'correct horse battery staple'])->save();
        }
        $this->alpha = User::query()->findOrFail($this->world['eastUser']->user_id);
        $this->bravo = User::query()->findOrFail($this->bravoMember->user_id);
    });

    function attempt(User $user): Testable
    {
        return Livewire::test(Login::class)->fillForm(['email' => $user->email, 'password' => 'correct horse battery staple'])->call('authenticate');
    }

    it('lets a member sign in through their own contract’s address', function () {
        $this->get(signInLink($this->a));

        attempt($this->alpha)->assertHasNoFormErrors();
    });

    it('gives a member of A no session when signing in through B’s address', function () {
        $this->get(signInLink($this->b));

        attempt($this->alpha)->assertHasFormErrors(['email']);
        $this->assertGuest('web');
    });

    it('gives a member of B no session through A’s address, and members still sign in at the plain address', function () {
        $this->get(signInLink($this->a));
        attempt($this->bravo)->assertHasFormErrors(['email']);
        $this->assertGuest('web');

        $this->get('/c/bad/login');
        attempt($this->bravo)->assertHasNoFormErrors();
    });

    it('does not tell a member of the wrong contract that their password was right', function () {
        $this->get(signInLink($this->b));

        $wrongContract = attempt($this->alpha);
        $this->get(signInLink($this->b));
        $wrongPassword = Livewire::test(Login::class)->fillForm(['email' => $this->alpha->email, 'password' => 'not it'])->call('authenticate');

        expect($wrongContract->errors()->toArray())->toBe($wrongPassword->errors()->toArray());
    });

    describe('at the one-time code and the final sign-in', function () {
        function passPassword(User $user): Testable
        {
            return attempt($user)
                ->assertHasNoFormErrors()
                ->assertSet('userUndertakingMultiFactorAuthentication', fn (?string $value) => filled($value));
        }

        function submitCode(Testable $page, User $user): Testable
        {
            return $page->fillForm(['app' => ['code' => totp($user)]], 'multiFactorChallengeForm')->call('authenticate');
        }

        it('signs a member in with a valid code through their own contract’s address', function () {
            $this->get(signInLink($this->a));

            submitCode(passPassword($this->alpha), $this->alpha)->assertHasNoErrors();

            $this->assertAuthenticatedAs($this->alpha, 'web');
        });

        it('gives a member of A no challenge through B’s address', function () {
            $this->get(signInLink($this->b));

            attempt($this->alpha)
                ->assertHasFormErrors(['email'])
                ->assertSet('userUndertakingMultiFactorAuthentication', null);
            $this->assertGuest('web');
        });

        it('refuses the code submission when the remembered contract changed to B after the password step', function () {
            $this->get(signInLink($this->a));
            $page = passPassword($this->alpha);

            $this->get(signInLink($this->b));
            submitCode($page, $this->alpha);

            $this->assertGuest('web');
        });

        it('signs in with a valid code when the remembered contract was cleared after the password step', function () {
            $this->get(signInLink($this->a));
            $page = passPassword($this->alpha);

            $this->get('/c/bad/login');
            submitCode($page, $this->alpha)->assertHasNoErrors();

            $this->assertAuthenticatedAs($this->alpha, 'web');
        });
    });

    it('shows the plain page after the contract’s key is rotated', function () {
        $this->get(signInLink($this->a));
        $old = $this->a->entry_key;
        signedIn($this->staff);
        $this->service->rotateEntryKey($this->a, $this->staff);
        auth('staff')->logout();

        $page = $this->get('/login')->assertOk()->assertDontSee('Alpha Uniforms');
        expect($page->getContent())->not->toContain('/c/'.$old)->not->toContain('/logo?');
    });

    it('refuses staff and guests', function () {
        auth('web')->logout();
        $this->get(signInLink($this->a));
        Livewire::test(Login::class)->fillForm(['email' => 'nobody@example.test', 'password' => 'x'])->call('authenticate')->assertHasFormErrors(['email']);
        $this->assertGuest('web');
    });
});

describe('the staff screen', function () {
    function brandingTabFor(Contract $contract)
    {
        return Livewire::withQueryParams(['group' => 'client', 'tab' => 'branding'])->test(ContractEditor::class, ['contract' => $contract->slug]);
    }

    it('shows the link and rotates the key only with the permission, and audits the rotation', function () {
        signedIn($staff = staffWith(['ViewAny:Contract', ContractBranding::PERMISSION, ContractBranding::VIEW_PERMISSION]));
        Filament::setCurrentPanel(Filament::getPanel('lunar'));
        $old = $this->a->entry_key;

        brandingTabFor($this->a)->assertSee('/c/'.$old.'/login')->callAction('rotateKey')->assertHasNoActionErrors();
        brandingTabFor($this->a)->assertSee('/c/'.$this->a->fresh()->entry_key.'/login')->assertDontSee('/c/'.$old.'/login');

        $audit = Audit::query()->where('auditable_type', Contract::class)->where('auditable_id', $this->a->id)->where('event', 'updated')->latest('id')->first();
        expect($this->a->fresh()->entry_key)->not->toBe($old)->and($audit->old_values['entry_key'])->toBe($old)->and($audit->user_id)->toBe($staff->id);
    });

    it('refuses rotation, and hides the link, from staff who may only view', function () {
        signedIn(staffWith(['ViewAny:Contract', ContractBranding::VIEW_PERMISSION]));
        Filament::setCurrentPanel(Filament::getPanel('lunar'));

        $key = $this->a->entry_key;
        brandingTabFor($this->a)->assertDontSee('/c/'.$key.'/login')->call('mountAction', 'rotateKey')->call('callMountedAction');
        expect($this->a->fresh()->entry_key)->toBe($key);
        expect(fn () => $this->service->rotateEntryKey($this->a, auth('staff')->user()))->toThrow(AuthorizationException::class);
    });

    it('is refused by the database for a malformed key', function () {
        expect(fn () => DB::table('contracts')->where('id', $this->a->id)->update(['entry_key' => 'short']))->toThrow(QueryException::class);
    });
});
