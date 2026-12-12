{{-- One order for staff, Figma 2:9 and 26:3: items with who paid, comments, timeline; person, contract, delivery and payment beside. Escaped output only. --}}
@php
    use App\Lunar\Staff\Cents;

    $tones = ['info' => 'su-tone-info', 'success' => 'su-tone-success', 'violet' => 'su-tone-violet'];
    $barColours = ['company' => '#3b6fe0', 'allowance' => '#2e9e57', 'card' => '#7c5cf0'];
    $initials = fn (string $name): string => mb_strtoupper(collect(preg_split('/\s+/', trim($name)))->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode(''));
@endphp
<x-filament-panels::page>
    <div class="grid items-start gap-5 text-sm text-[#101828] dark:text-white lg:grid-cols-[minmax(0,1fr)_320px]" data-test="order-page">
        <div class="flex min-w-0 flex-col gap-5">
            <section class="su-card flex flex-col" style="height:auto" aria-label="Items" data-test="order-items">
                <div class="flex items-center justify-between px-5 pb-3 pt-4">
                    <h2 class="su-h3">Items · {{ count($page['items']) }}</h2>
                </div>
                <table class="w-full text-left">
                    <thead>
                        <tr class="border-y border-[#eaecf0] bg-[#f9fafb] text-xs font-medium text-[#667085]">
                            <th class="px-5 py-2">Item</th><th class="px-2 py-2 text-right">Qty</th><th class="px-2 py-2 text-right">Price</th><th class="px-2 py-2">Who paid</th><th class="px-5 py-2 text-right">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($page['items'] as $item)
                            <tr class="border-b border-[#eaecf0] align-top" data-test="order-item">
                                <td class="px-5 py-3">
                                    <span class="block font-medium">{{ $item['label'] }}</span>
                                    @if ($item['note'] !== null)<span class="block text-xs text-[#667085]">{{ $item['note'] }}</span>@endif
                                </td>
                                <td class="px-2 py-3 text-right">{{ $item['quantity'] }}</td>
                                <td class="px-2 py-3 text-right">{{ $item['unit'] }}</td>
                                <td class="px-2 py-3">
                                    @foreach ($item['pills'] as $pill)
                                        <span class="inline-flex rounded-md px-2 py-0.5 text-xs font-medium {{ $tones[$pill['tone']] ?? 'su-tone-neutral' }}" data-test="payer-pill">{{ $pill['text'] }}</span>
                                    @endforeach
                                </td>
                                <td class="px-5 py-3 text-right font-semibold @if ($item['struck']) text-[#98a2b3] line-through @endif">{{ $item['total'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <div class="grid gap-6 px-5 py-4 md:grid-cols-2">
                    <div>
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-[#667085]">Who paid</p>
                        <div class="mt-2 flex h-2 overflow-hidden rounded-full bg-[#eef0f3]" role="img" aria-label="Who paid">
                            @foreach ($page['paid'] as $slice)
                                @if ($slice['percent'] > 0)<span style="width: {{ $slice['percent'] }}%; background: {{ $barColours[$slice['key']] }}"></span>@endif
                            @endforeach
                        </div>
                        <ul class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-[#475467]">
                            @foreach ($page['paid'] as $slice)
                                <li class="flex items-center gap-1.5"><span class="size-2 rounded-full" style="background: {{ $barColours[$slice['key']] }}"></span>{{ $slice['label'] }} {{ $slice['value'] }}</li>
                            @endforeach
                        </ul>
                    </div>
                    <dl class="flex flex-col gap-1.5 text-[13px]" data-test="order-totals">
                        @foreach ($page['totals'] as $label => $value)
                            @continue($value === '')
                            <div @class(['flex justify-between', 'font-semibold' => in_array($label, ['Total', 'Net'], true), 'text-[#475467]' => ! in_array($label, ['Total', 'Net'], true)])>
                                <dt>{{ $label }}</dt><dd @class(['text-[#b42323]' => $label === 'Refunded'])>{{ $value }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </div>
            </section>

            <section class="su-card p-5" style="height:auto" aria-label="Fulfilment" data-test="order-fulfilment">
                @include('filament.orders.shipping', ['shipping' => $shipping])
            </section>

            @include('filament.comments.thread', $comments)

            <section class="su-card flex flex-col gap-4 p-5" style="height:auto" aria-label="Timeline" data-test="order-timeline">
                <h2 class="su-h3">Timeline</h2>
                <ol class="flex flex-col gap-4">
                    @forelse ($page['timeline'] as $event)
                        <li class="flex items-start justify-between gap-4">
                            <div>
                                <p class="font-medium">{{ $event['text'] }}</p>
                                @if ($event['detail'] !== null && $event['detail'] !== '')
                                    <p class="text-xs text-[#667085]">
                                        @if ($event['url'] !== null)<a href="{{ $event['url'] }}" target="_blank" rel="noopener noreferrer" class="text-[#2850c8] underline">{{ $event['detail'] }}</a>@else{{ $event['detail'] }}@endif
                                    </p>
                                @endif
                            </div>
                            <span class="shrink-0 text-xs text-[#667085]">{{ $event['when'] }}</span>
                        </li>
                    @empty
                        <li class="text-[#667085]">Nothing has happened to this order yet.</li>
                    @endforelse
                </ol>
            </section>
        </div>

        <aside class="flex flex-col gap-4">
            <section class="su-card flex flex-col gap-3 p-4" style="height:auto" data-test="order-person">
                <h2 class="su-h3">Person</h2>
                <div class="flex items-center gap-3">
                    <span class="su-avatar size-8">{{ $initials($page['person']['name']) }}</span>
                    <div><p class="font-medium">{{ $page['person']['name'] }}</p><p class="text-xs text-[#667085]">{{ $page['person']['role'] }}</p></div>
                </div>
                @if ($page['person']['email'])<div><p class="text-xs text-[#667085]">Email</p><p class="text-[#2850c8]">{{ $page['person']['email'] }}</p></div>@endif
            </section>
            <section class="su-card flex flex-col gap-3 p-4" style="height:auto" data-test="order-contract">
                <h2 class="su-h3">Contract</h2>
                <div><p class="font-medium">{{ $contractName }}</p>@if ($page['contract']['version'] !== null)<p class="text-xs text-[#667085]">Rules from version {{ $page['contract']['version'] }} applied</p>@endif</div>
                @foreach ($page['contract']['fields'] as $field)
                    <div><p class="text-xs text-[#667085]">{{ $field['label'] }}</p><p>{{ $field['value'] }}</p></div>
                @endforeach
            </section>
            <section class="su-card flex flex-col gap-3 p-4" style="height:auto" data-test="order-delivery">
                <h2 class="su-h3">Delivery</h2>
                <div><p class="text-xs text-[#667085]">Ship to</p><p>{{ $page['delivery']['address'] ?? 'No delivery address on this order.' }}</p></div>
                @foreach ($page['delivery']['shipments'] as $shipment)
                    <div>
                        <p class="text-xs text-[#667085]">{{ $shipment['carrier'] !== '' ? $shipment['carrier'] : 'Shipment' }} · {{ $shipment['date'] }}</p>
                        @if ($shipment['url'] !== null)<a href="{{ $shipment['url'] }}" target="_blank" rel="noopener noreferrer" class="text-[#2850c8] underline">{{ $shipment['tracking'] }}</a>@else<p>{{ $shipment['tracking'] }}</p>@endif
                    </div>
                @endforeach
                <div class="flex flex-col gap-0.5 border-t border-[#eaecf0] pt-2 text-xs text-[#667085]">
                    <span>Delivered: {{ $billable->deliveredLabel() !== '' ? $billable->deliveredLabel() : '—' }}</span>
                    <span>Billable from: {{ $billable->label() !== '' ? $billable->label() : '—' }} · Billing cycle: {{ $billable->cycleDays === null ? 'not set' : $billable->cycleDays.' days' }}</span>
                </div>
            </section>
            <section class="su-card flex flex-col gap-2 p-4" style="height:auto" data-test="order-payment">
                <h2 class="su-h3">Payment</h2>
                @foreach ($page['payment'] as $label => $value)
                    <div class="flex justify-between text-[13px]"><span class="text-[#667085]">{{ $label }}</span><span class="font-medium">{{ $value }}</span></div>
                @endforeach
                @foreach ($refunds as $refund)
                    <p class="text-xs text-[#667085]">Refund #{{ $refund->id }}: {{ Cents::format($refund->amount_cents) }}, {{ $refund->status->label() }}@if ($refund->alternative_refund_reference !== null) (repaid another way: {{ $refund->alternative_refund_reference }})@endif</p>
                @endforeach
            </section>
        </aside>
    </div>
</x-filament-panels::page>
