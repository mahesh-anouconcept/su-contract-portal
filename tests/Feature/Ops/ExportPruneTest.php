<?php

use App\Filament\Exports\TeamOrderExporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Storage;

/*
 * Exported files hold people's names. They are removed, with their records, after the retention
 * time (24 hours by default), by a scheduled command.
 */

beforeEach(function () {
    Storage::fake('local');
    $this->owner = clientWorld()['owner'];
    $this->exportAged = function (int $hours): Export {
        $export = Export::query()->create([
            'file_disk' => 'local', 'file_name' => 'orders', 'exporter' => TeamOrderExporter::class,
            'total_rows' => 1, 'user_id' => $this->owner->user_id,
        ]);
        Storage::disk('local')->put($export->getFileDirectory().'/0000000000000001.csv', "Order,For\n1,Sam Wearer\n");
        Export::query()->whereKey($export->getKey())->toBase()->update(['created_at' => now()->subHours($hours)]);

        return $export;
    };
});

it('removes the file and the record of an export older than the retention time, and keeps a newer one', function () {
    $old = ($this->exportAged)(25);
    $fresh = ($this->exportAged)(2);

    $this->artisan('exports:prune')->assertSuccessful();

    Storage::disk('local')->assertMissing($old->getFileDirectory().'/0000000000000001.csv');
    Storage::disk('local')->assertExists($fresh->getFileDirectory().'/0000000000000001.csv');
    expect(Export::query()->whereKey($old->getKey())->exists())->toBeFalse()
        ->and(Export::query()->whereKey($fresh->getKey())->exists())->toBeTrue();
});

it('follows the configured retention time', function () {
    config(['ops.export_retention_hours' => 1]);
    $export = ($this->exportAged)(2);

    $this->artisan('exports:prune')->assertSuccessful();

    expect(Export::query()->whereKey($export->getKey())->exists())->toBeFalse();
});

it('removes the record of an export whose file is already gone', function () {
    $export = ($this->exportAged)(30);
    Storage::disk('local')->deleteDirectory($export->getFileDirectory());

    $this->artisan('exports:prune')->assertSuccessful();

    expect(Export::query()->count())->toBe(0);
});

it('runs hourly from the schedule, without overlapping', function () {
    $event = collect(app(Schedule::class)->events())->first(fn (Event $scheduled): bool => $scheduled->description === 'exports-prune');

    expect($event->expression)->toBe('0 * * * *')->and($event->withoutOverlapping)->toBeTrue();
});
