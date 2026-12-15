<?php

use App\Auth\StaffRoles;
use App\Branding\ContractBrand;
use App\Branding\ContractBranding;
use App\Filament\Staff\Pages\ContractBrandPage;
use App\Models\Account;
use App\Models\Audit;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Filament\Support\Colors\Color;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Storage::fake('local');
    $this->world = clientWorld();
    $this->a = $this->world['contract'];
    $this->b = Contract::factory()->create(['name' => 'Bravo Co']);
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->staff = signedIn(staffWith([ContractBranding::PERMISSION, ContractBranding::VIEW_PERMISSION]));
});

function brandInput(array $overrides = []): array
{
    return ['brand_welcome_heading' => 'Alpha welcome', 'brand_primary' => '#1F3A8A', 'brand_accent' => '#8FB949', ...$overrides];
}

function saveBrand(Contract $contract, array $input = [], ?UploadedFile $logo = null): Contract
{
    return app(ContractBranding::class)->save($contract, brandInput($input), $logo, Auth::guard('staff')->user());
}

describe('colours', function () {
    it('accepts exactly #RRGGBB and stores it in capitals', function () {
        saveBrand($this->a, ['brand_primary' => '#1f3a8a']);

        expect($this->a->fresh()->brand_primary)->toBe('#1F3A8A');
    });

    it('refuses anything else, including CSS injection', function (string $bad) {
        expect(fn () => saveBrand($this->a, ['brand_primary' => $bad]))->toThrow(ValidationException::class)
            ->and(fn () => saveBrand($this->a, ['brand_accent' => $bad]))->toThrow(ValidationException::class)
            ->and($this->a->fresh()->brand_primary)->toBeNull();
    })->with([
        'name' => 'red', 'short' => '#123', 'no hash' => '1F3A8A', 'trailing newline' => "#1F3A8A\n",
        'declaration' => '#1F3A8A; background: url(//evil.test/x)', 'closing brace' => '#1F3A8A}</style><script>alert(1)</script>',
        'expression' => 'rgb(0,0,0)', 'long' => '#1F3A8A00',
    ]);

    it('refuses a colour sent as a list', function () {
        expect(fn () => saveBrand($this->a, ['brand_primary' => ['#1F3A8A']]))->toThrow(ValidationException::class);
    });

    it('refuses a primary colour white text cannot be read on', function () {
        expect(fn () => saveBrand($this->a, ['brand_primary' => '#FFFF00']))->toThrow(ValidationException::class, 'hard to read')
            ->and(contrastRatio('#242256'))->toBeGreaterThan(4.5);
    });

    it('lets a database row never produce an unsafe colour', function () {
        $row = Contract::factory()->make(['brand_primary' => 'red;}', 'brand_accent' => '#12']);

        expect(ContractBrand::for($row)->primary)->toBe(ContractBrand::DEFAULT_PRIMARY)->and(ContractBrand::for($row)->accent)->toBeNull();
    });

    it('is also refused by the database', function () {
        expect(fn () => DB::table('contracts')->where('id', $this->a->id)->update(['brand_primary' => 'red']))->toThrow(QueryException::class);
    });
});

function contrastRatio(string $hex): float
{
    return ContractBranding::contrastWithWhite($hex);
}

describe('logo', function () {
    it('re-encodes a PNG, JPG or WebP under a random name and keeps the old file when replaced', function (string $name) {
        saveBrand($this->a, [], UploadedFile::fake()->image($name, 300, 100));
        $first = $this->a->fresh()->brand_logo_path;

        expect($first)->toMatch(ContractBrand::LOGO_PATH);
        Storage::disk('local')->assertExists($first);
        expect(getimagesizefromstring(Storage::disk('local')->get($first))[2])->toBe(IMAGETYPE_PNG);

        saveBrand($this->a, [], UploadedFile::fake()->image($name, 100, 100));
        expect($this->a->fresh()->brand_logo_path)->not->toBe($first);
        Storage::disk('local')->assertExists($first);
    })->with(['logo.png', 'logo.jpg']);

    it('refuses SVG, HTML, PHP and renamed files', function (string $name, string $content) {
        expect(fn () => saveBrand($this->a, [], UploadedFile::fake()->createWithContent($name, $content)))->toThrow(ValidationException::class)
            ->and($this->a->fresh()->brand_logo_path)->toBeNull()
            ->and(Storage::disk('local')->allFiles())->toBe([]);
    })->with([
        'svg' => ['logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
        'svg as png' => ['logo.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
        'html' => ['logo.png', '<html><script>alert(1)</script></html>'],
        'php' => ['logo.png', '<?php system($_GET["c"]);'],
        'text' => ['logo.jpg', 'hello'],
    ]);

    it('refuses an image carrying code after valid image data by storing a clean re-encode only', function () {
        $png = UploadedFile::fake()->image('logo.png', 50, 50);
        file_put_contents($png->getRealPath(), file_get_contents($png->getRealPath()).'<?php system("id"); ?>');

        saveBrand($this->a, [], $png);

        expect(Storage::disk('local')->get($this->a->fresh()->brand_logo_path))->not->toContain('<?php');
    });

    it('refuses files over 1 MB and images over the pixel limits', function () {
        expect(fn () => saveBrand($this->a, [], UploadedFile::fake()->image('logo.png', 100, 100)->size(1025)))->toThrow(ValidationException::class, '1 MB')
            ->and(fn () => saveBrand($this->a, [], UploadedFile::fake()->image('logo.png', 2001, 10)))->toThrow(ValidationException::class, '2000')
            ->and(fn () => saveBrand($this->a, [], UploadedFile::fake()->image('logo.png', 10, 2001)))->toThrow(ValidationException::class, '2000')
            ->and($this->a->fresh()->brand_logo_path)->toBeNull();
    });

    it('removes the logo from the contract but keeps the file', function () {
        saveBrand($this->a, [], UploadedFile::fake()->image('logo.png', 40, 40));
        $path = $this->a->fresh()->brand_logo_path;

        saveBrand($this->a, ['remove_logo' => true]);

        expect($this->a->fresh()->brand_logo_path)->toBeNull();
        Storage::disk('local')->assertExists($path);
    });

    it('is refused by the database if the path is not one of ours', function () {
        expect(fn () => DB::table('contracts')->where('id', $this->a->id)->update(['brand_logo_path' => '../../.env']))->toThrow(QueryException::class);
    });
});

describe('permissions', function () {
    it('refuses staff without the permission, without MFA, and the view permission alone', function () {
        foreach ([staffWith([ContractBranding::VIEW_PERMISSION]), staffWith([ContractBranding::PERMISSION], ['app_authentication_secret' => null]), staffMember()] as $other) {
            signedIn($other);
            expect(fn () => saveBrand($this->a))->toThrow(AuthorizationException::class);
        }

        expect($this->a->fresh()->brand_welcome_heading)->toBeNull();
    });

    it('stores no logo file for a person who may not save', function () {
        foreach ([staffWith([ContractBranding::VIEW_PERMISSION]), staffMember()] as $other) {
            signedIn($other);
            expect(fn () => saveBrand($this->a, [], UploadedFile::fake()->image('logo.png', 300, 100)))->toThrow(AuthorizationException::class);
        }

        expect(Storage::disk('local')->allFiles())->toBe([])->and($this->a->fresh()->brand_logo_path)->toBeNull();
    });

    it('lets staff with the permission save', function () {
        saveBrand($this->a);

        expect($this->a->fresh()->brand_welcome_heading)->toBe('Alpha welcome');
    });

    it('opens the page only with the view permission', function () {
        $this->get('/admin/contract-branding')->assertRedirectContains('tab=branding');

        signedIn(staffWith([ContractBranding::PERMISSION]));
        $this->flushSession();
        signedIn(staffWith(['ViewAny:Staff']));
        $this->get('/admin/contract-branding')->assertForbidden();
    });

    it('hides and refuses the edit button for staff who may only view', function () {
        signedIn(staffWith([ContractBranding::VIEW_PERMISSION]));

        assertHeaderActionRefused(ContractBrandPage::class, 'editBrand', brandInput());
        expect($this->a->fresh()->brand_welcome_heading)->toBeNull();
    });

    it('saves from the screen for the chosen contract, including an upload', function () {
        Livewire::withQueryParams(['contract' => $this->b->slug])->test(ContractBrandPage::class)
            ->callAction('editBrand', [...brandInput(['brand_welcome_heading' => 'Bravo welcome']), 'logo' => UploadedFile::fake()->image('logo.png', 80, 40)])
            ->assertHasNoActionErrors();

        expect($this->b->fresh()->brand_welcome_heading)->toBe('Bravo welcome')->and($this->b->fresh()->brand_logo_path)->not->toBeNull()
            ->and($this->a->fresh()->brand_welcome_heading)->toBeNull();
    });

    it('refuses a bad colour from the screen and changes nothing', function () {
        Livewire::withQueryParams(['contract' => $this->a->slug])->test(ContractBrandPage::class)
            ->callAction('editBrand', brandInput(['brand_primary' => 'red;}']));

        expect($this->a->fresh()->brand_primary)->toBeNull();
    });
});

describe('audit', function () {
    it('records every change with before and after values and the actor', function () {
        saveBrand($this->a, ['brand_welcome_heading' => 'First']);
        saveBrand($this->a, ['brand_welcome_heading' => 'Second'], UploadedFile::fake()->image('logo.png', 40, 40));

        $audit = Audit::query()->where('auditable_type', Contract::class)->where('auditable_id', $this->a->id)->where('event', 'updated')->latest('id')->first();

        expect($audit->old_values['brand_welcome_heading'])->toBe('First')->and($audit->new_values['brand_welcome_heading'])->toBe('Second')
            ->and($audit->new_values['brand_logo_path'])->toMatch(ContractBrand::LOGO_PATH)
            ->and($audit->contract_id)->toBe($this->a->id)
            ->and($audit->user_id)->toBe($this->staff->id);
    });
});

describe('temporary uploads', function () {
    it('refuses an SVG and an oversized temporary upload at the Livewire upload endpoint', function () {
        $rules = config('livewire.temporary_file_upload.rules');

        expect(Validator::make(['file' => UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')], ['file' => $rules])->fails())->toBeTrue()
            ->and(Validator::make(['file' => UploadedFile::fake()->image('big.png', 10, 10)->size(1025)], ['file' => $rules])->fails())->toBeTrue()
            ->and(Validator::make(['file' => UploadedFile::fake()->image('ok.png', 10, 10)], ['file' => $rules])->passes())->toBeTrue()
            ->and(config('livewire.temporary_file_upload.preview_mimes'))->not->toContain('svg');
    });

    it('refuses an SVG sent through Livewire’s own upload on the branding form', function () {
        Livewire::withQueryParams(['contract' => $this->a->slug])->test(ContractBrandPage::class)
            ->mountAction('editBrand')
            ->set('mountedActions.0.data.logo', [UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>')])
            ->assertHasErrors();
    });
});

describe('the client panel', function () {
    function openPortalAs($membership): void
    {
        usePanel('portal');
        actAs($membership);
        app(ContractContext::class)->clear();
    }

    it('shows a contract its own brand and nobody else’s', function () {
        publishClientIdentity($this->a, 'Alpha Uniforms');
        $this->b->forceFill(['client_name' => 'Bravo Uniforms'])->save();
        saveBrand($this->a, [], UploadedFile::fake()->image('logo.png', 60, 30));
        $bravoMember = inContract($this->b, function () {
            $account = Account::factory()->create();
            $role = ClientRole::factory()->create(['level' => 10]);

            return clientMember($account, $role);
        });
        saveBrand($this->b, ['brand_primary' => '#7F1D1D', 'brand_logo_path' => null]);

        openPortalAs($this->world['eastUser']);
        $page = $this->get('/my-details');
        $page->assertOk()->assertSee('Alpha Uniforms')->assertDontSee('Bravo Uniforms')
            ->assertSee(route('brand.logo', absolute: false), false);
        $alphaPrimary = Color::hex('#1F3A8A')[600];
        $bravoPrimary = Color::hex('#7F1D1D')[600];
        expect($page->getContent())->toContain($alphaPrimary)->not->toContain($bravoPrimary);

        openPortalAs($bravoMember);
        $page = $this->get('/my-details');
        $page->assertOk()->assertSee('Bravo Uniforms')->assertDontSee('Alpha Uniforms')->assertDontSee('/brand/logo?', false);
        expect($page->getContent())->toContain($bravoPrimary)->not->toContain($alphaPrimary);
    });

    it('shows the help contact escaped, and the Southern Uniforms brand when nothing is set', function () {
        publishClientIdentity($this->a, 'Alpha Uniforms', ['use_business_details' => false, 'email' => 'pat@alpha.test', 'phone' => '02 9000 0000', 'note' => '<script>alert(1)</script>']);

        openPortalAs($this->world['eastUser']);
        $this->get('/my-details')->assertOk()->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false)->assertSee('pat@alpha.test')->assertSee('Phone 02 9000 0000');

        $bare = inContract($this->b, fn () => clientMember(Account::factory()->create(), ClientRole::factory()->create(['level' => 10])));
        openPortalAs($bare);
        $this->get('/my-details')->assertOk()->assertSee('Southern Uniforms')->assertDontSee('Supplied by Southern Uniforms')->assertDontSee('Need help?');
    });

    it('encodes the help email in the mailto link, and still shows it as text', function () {
        publishClientIdentity($this->a, 'Alpha Uniforms', ['use_business_details' => false, 'email' => 'pat+orders@alpha.test']);

        openPortalAs($this->world['eastUser']);
        $this->get('/my-details')->assertOk()->assertSee('href="mailto:pat%2Borders@alpha.test"', false)->assertSee('pat+orders@alpha.test')->assertDontSee('mailto:pat+orders@alpha.test', false);
    });

    it('escapes the display name', function () {
        publishClientIdentity($this->a, '<img src=x onerror=alert(1)>');

        openPortalAs($this->world['eastUser']);
        $this->get('/my-details')->assertOk()->assertDontSee('<img src=x onerror=alert(1)>', false);
    });

    it('serves only the signed-in person’s own contract logo, as an image', function () {
        saveBrand($this->a, [], UploadedFile::fake()->image('logo.png', 60, 30));
        $bravoMember = inContract($this->b, fn () => clientMember(Account::factory()->create(), ClientRole::factory()->create(['level' => 10])));

        openPortalAs($this->world['eastUser']);
        $this->get('/brand/logo')->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');

        openPortalAs($bravoMember);
        $this->get('/brand/logo')->assertNotFound();
        $this->get('/brand/logo?contract='.$this->a->slug)->assertNotFound();
    });

    it('does not serve a logo to guests or to staff', function () {
        saveBrand($this->a, [], UploadedFile::fake()->image('logo.png', 60, 30));

        $this->flushSession();
        auth('web')->logout();
        $this->get('/brand/logo')->assertRedirect();
    });
});
