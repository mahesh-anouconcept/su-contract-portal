{{-- Catalogue, Rules and Branding steps: why it is asked, what is done so far, and the place that does it. --}}
@php($card = 'rounded-xl border border-[#e4e7ec] bg-white dark:border-white/10 dark:bg-gray-900')
<div class="{{ $card }} flex flex-col gap-4 p-6" data-test="setup-step-link">
    <h2 class="text-lg font-semibold leading-[26px] tracking-[-0.2px] text-[#0e1726] dark:text-white">{{ $title }}</h2>
    <p class="max-w-2xl text-[13px] leading-[18px] text-[#475467]"><span class="font-medium text-[#0e1726] dark:text-white">Why we ask: </span>{{ $why }}</p>
    @foreach ($overview['groups'] as $group)
        @if (in_array($group['title'], match ($title) { 'Catalogue and prices' => ['Catalogue and prices'], 'Contract rules' => ['Contract rules'], default => ['Branding'] }, true))
            <ul class="divide-y divide-[#eef0f3] rounded-lg border border-[#eef0f3]">
                @foreach ($group['rows'] as $row)
                    <li class="flex items-center gap-3 px-4 py-2.5 text-[13px] leading-[18px]">
                        @if ($row['done'])<span class="flex size-5 shrink-0 items-center justify-center rounded-full bg-[#2e9e57] text-white"><x-filament::icon icon="heroicon-m-check" class="size-3" /></span>@else<span class="size-5 shrink-0 rounded-full border border-[#d0d5dd]"></span>@endif
                        <span class="flex-1 {{ $row['done'] ? 'text-[#667085]' : 'text-[#0e1726] dark:text-white' }}">{{ $row['label'] }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    @endforeach
    @if ($url)
        <div><a href="{{ $url }}" class="inline-flex h-9 items-center rounded-lg bg-[#242256] px-3.5 text-sm font-medium leading-5 text-white shadow-[0_1px_1px_#1018280d] hover:bg-[#302d73]">{{ $label }}</a></div>
    @else
        <p class="text-xs font-medium leading-4 text-[#667085]">You don’t have access to this page. Ask a colleague who does.</p>
    @endif
</div>
