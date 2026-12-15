<div class="flex flex-col gap-5">
    @if ($area) @include('filament.staff.contract-area.header', $area) @endif
    <div class="flex flex-wrap items-center gap-3">
        <div class="flex min-w-0 flex-1 flex-col gap-0.5">
            <h1 class="text-2xl font-semibold leading-8 tracking-[-0.4px] text-[#0e1726] dark:text-white">{{ $title }}</h1>
            @if ($subheading)<p class="text-sm text-[#475467] dark:text-gray-400">{{ $subheading }}</p>@endif
        </div>
        <div class="flex flex-wrap items-center gap-2"><x-filament::actions :actions="$actions" /></div>
    </div>
</div>
