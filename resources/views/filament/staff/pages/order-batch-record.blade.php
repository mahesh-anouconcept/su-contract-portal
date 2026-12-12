{{-- One bulk order for staff, Figma 29:699: the people in it, the shared comments, and totals, approval, delivery and contract beside. Escaped output only. --}}
@php
    $tones = ['info' => 'su-tone-info', 'success' => 'su-tone-success', 'violet' => 'su-tone-violet', 'warning' => 'su-tone-warning', 'neutral' => 'su-tone-neutral'];
    $initials = fn (string $name): string => mb_strtoupper(collect(preg_split('/\s+/', trim($name)))->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode(''));
    $people = $showAll ? $page['people'] : array_slice($page['people'], 0, 6);
    $more = count($page['people']) - count($people);
@endphp
<x-filament-panels::page>
    <div class="flex flex-col gap-5 text-sm text-[#101828] dark:text-white" data-test="batch-page">
        <div class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_340px]">
            <div class="flex min-w-0 flex-col gap-5">
                <section class="su-card flex flex-col" style="height:auto" aria-label="People in this order" data-test="batch-people">
                    <div class="px-5 py-4">
                        <h2 class="su-h3">People in this order · {{ $page['count'] }}</h2>
                        <p class="text-[13px] text-[#475467]">Each person gets their own packed bag with their name on it.</p>
                    </div>
                    <table class="w-full text-left">
                        <thead>
                            <tr class="border-y border-[#eef0f3] bg-[#fbfbfc] text-xs font-medium text-[#475467]">
                                <th class="px-5 py-2.5">Person</th><th class="w-[150px] py-2.5">Items</th><th class="w-[200px] py-2.5">Who pays</th><th class="w-[80px] px-5 py-2.5 text-right">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($people as $person)
                                <tr class="border-b border-[#eef0f3] align-middle" data-test="batch-person">
                                    <td class="px-5 py-3">
                                        <a href="{{ $orderUrl($person['order_id']) }}" class="block text-[13px] font-medium text-[#0e1726] hover:underline">{{ $person['name'] }}</a>
                                        <span class="block text-xs font-medium text-[#667085]">{{ $person['role'] }}</span>
                                    </td>
                                    <td class="py-3 pr-3 text-[13px]">{{ $person['items'] }}</td>
                                    <td class="py-3 pr-3"><span class="flex flex-wrap gap-1">@foreach ($person['pills'] as $pill)<span class="su-pill {{ $tones[$pill['tone']] }}" data-test="payer-pill">{{ $pill['text'] }}</span>@endforeach</span></td>
                                    <td class="px-5 py-3 text-right text-[13px]">{{ $person['total'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    @if ($more > 0 || $showAll && count($page['people']) > 6)
                        <div class="px-5 py-3"><button type="button" wire:click="toggleAll" class="text-[13px] font-medium text-[#2451c2]" data-test="batch-toggle">{{ $showAll ? 'Show fewer people' : 'Show '.$more.' more '.($more === 1 ? 'person' : 'people') }}</button></div>
                    @endif
                </section>

                @include('filament.comments.thread', $comments)
            </div>

            <aside class="flex flex-col gap-5">
                <section class="su-card flex flex-col gap-3 p-5" style="height:auto" data-test="batch-totals">
                    <h2 class="su-h3">Order total</h2>
                    @foreach ($page['totals'] as $label => $value)
                        @if ($label === 'Total')<div class="h-px bg-[#eef0f3]"></div>@endif
                        <div @class(['flex justify-between', 'text-sm font-medium text-[#0e1726]' => $label === 'Total', 'text-[13px]' => $label !== 'Total'])><span @class(['text-[#475467]' => $label !== 'Total'])>{{ $label }}</span><span>{{ $value }}</span></div>
                    @endforeach
                </section>

                <section class="su-card flex flex-col gap-2.5 p-5" style="height:auto" data-test="batch-approval">
                    <h2 class="su-h3">Approval</h2>
                    @if ($page['waiting'] !== [])
                        <div class="flex items-start gap-2.5 rounded-[10px] bg-[#fff7e6] p-3 text-[13px] text-[#a15c07]">
                            <x-filament::icon icon="heroicon-m-clock" class="mt-0.5 size-4 shrink-0" />
                            <p>{{ count($page['waiting']) }} of {{ $page['count'] }} {{ $page['count'] === 1 ? 'order waits' : 'orders wait' }} for Southern Uniforms approval before {{ count($page['waiting']) === 1 ? 'it goes' : 'they go' }} to the warehouse.</p>
                        </div>
                        @if ($canApprove)
                            <div class="flex gap-2">
                                <button type="button" wire:click="mountAction('approveAll')" class="h-9 flex-1 rounded-lg bg-[#242256] text-sm font-medium text-white" data-test="batch-approve">Approve</button>
                                <button type="button" wire:click="mountAction('sendBackAll')" class="h-9 flex-1 rounded-lg border border-[#d0d5dd] bg-white text-sm font-medium text-[#0e1726]" data-test="batch-send-back">Send back</button>
                            </div>
                        @endif
                    @else
                        <p class="text-[13px] text-[#475467]">No order in this bulk order waits for approval.</p>
                    @endif
                </section>

                <section class="su-card flex flex-col gap-2 p-5" style="height:auto" data-test="batch-delivery">
                    <h2 class="su-h3">Delivery</h2>
                    <p class="text-xs font-medium text-[#667085]">Ship to</p>
                    <p class="text-[13px]">{{ $page['delivery'] ?? 'No delivery address on these orders.' }}</p>
                </section>

                <section class="su-card flex flex-col gap-2 p-5" style="height:auto" data-test="batch-contract">
                    <h2 class="su-h3">Contract</h2>
                    <div class="flex items-center gap-2">
                        <span class="flex size-7 items-center justify-center rounded-md bg-[#f4f0ff] text-xs font-medium text-[#5b3cc4]">{{ $initials($contractName) }}</span>
                        <span class="text-[13px]">{{ $contractName }}@if ($page['version'] !== null) · version {{ $page['version'] }}@endif</span>
                    </div>
                    @foreach ($page['fields'] as $field)<p class="text-[13px] text-[#475467]">{{ $field['label'] }}: {{ $field['value'] }}</p>@endforeach
                </section>
            </aside>
        </div>
    </div>
</x-filament-panels::page>
