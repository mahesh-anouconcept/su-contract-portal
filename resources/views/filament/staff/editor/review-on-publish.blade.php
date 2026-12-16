<div class="flex flex-col gap-1.5 text-sm" data-test="on-publish">
    <p class="font-medium leading-5 text-[#0e1726]">On publish</p>
    <ul class="flex flex-col gap-1 text-[13px] leading-[18px] text-[#475467]">
        @if ($invites > 0)<li class="flex gap-2"><x-filament::icon icon="heroicon-m-check" class="size-4 shrink-0" />{{ number_format($invites) }} {{ $invites === 1 ? 'invite is' : 'invites are' }} sent</li>@endif
        <li class="flex gap-2"><x-filament::icon icon="heroicon-m-check" class="size-4 shrink-0" />The shop opens for {{ $client }}</li>
        <li class="flex gap-2"><x-filament::icon icon="heroicon-m-check" class="size-4 shrink-0" />Version {{ $number }} is frozen; orders keep the version they were placed under</li>
    </ul>
</div>
