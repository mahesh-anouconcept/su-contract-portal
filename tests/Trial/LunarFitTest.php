<?php

namespace Tests\Trial;

use Composer\InstalledVersions;
use Illuminate\Foundation\PackageManifest;
use Lunar\Admin\LunarPanelProvider;
use Lunar\Admin\Support\Facades\LunarPanel;
use Lunar\Models\Cart;
use Tests\TestCase;

class LunarFitTest extends TestCase
{
    public function test_stable_lunar_and_its_filament_panel_boot_on_the_pinned_stack(): void
    {
        $this->assertSame('8.3', PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION);
        $this->assertStringStartsWith('13.', app()->version());
        $this->assertSame('1.5.0', InstalledVersions::getPrettyVersion('lunarphp/lunar'));
        $this->assertStringStartsWith('4.', InstalledVersions::getVersion('filament/filament'));
        $this->assertContains(LunarPanelProvider::class, app(PackageManifest::class)->providers());

        $panel = LunarPanel::getPanel();
        $this->assertSame('lunar', $panel->getPath());
        $this->assertSame('staff', $panel->getAuthGuard());
        $this->assertNotEmpty($panel->getResources());
        $this->get('/lunar')->assertRedirect('/lunar/login');
        $this->assertSame('lunar_carts', (new Cart)->getTable());
    }
}
