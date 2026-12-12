<x-filament-widgets::widget>
    <div class="su-card" data-test="recent-activity">
        @include('filament.staff.dashboard.card-head', ['title' => 'Recent activity', 'caption' => 'Everyone’s changes, newest first', 'link' => $all, 'linkLabel' => 'Activity log'])
        <ul class="flex flex-col gap-3.5 px-5 pt-1 pb-5">
            @forelse ($rows as $row)
                <li class="flex items-start gap-2.5">
                    <span class="su-avatar size-6" aria-hidden="true">{{ $row['initials'] }}</span>
                    <div class="min-w-0 flex-1">
                        <p class="su-small"><span class="font-medium text-(--text-primary)">{{ $row['actor'] }}</span>{{ $row['rest'] }}</p>
                        <p class="su-caption mt-0.5">{{ $row['contract'] ? $row['contract'].' · ' : '' }}{{ $row['when']->diffForHumans() }}</p>
                    </div>
                </li>
            @empty
                <li class="su-small py-4 text-center">No activity yet.</li>
            @endforelse
        </ul>
    </div>
</x-filament-widgets::widget>
