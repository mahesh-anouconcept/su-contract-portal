@if ($created['items'] === [])
                                <div class="q">Ready to go live <span class="tip" title="Everything it needs is in. The contract starts today. Nobody can sign in or order until it is live, and the main admin’s invitation is sent when it goes live.">{!! $tipIcon !!}</span></div>
                                <div style="font-size:14px;color:#374151">Starts {{ $created['starts'] }}</div>
                                <div class="na-opts">
                                    @if ($created['canGoLive'])
                                        <button type="button" class="na-go" wire:click="goLive" wire:loading.attr="disabled" wire:target="goLive">Go live</button>
                                    @else
                                        <button type="button" class="na-go" disabled title="Going live needs the permission to publish contracts.">Go live</button>
                                    @endif
                                    <a class="na-pill" href="{{ $created['url'] }}">Review details first</a>
                                </div>
                            @else
                                <div class="q">Not ready to go live yet</div>
                                @foreach ($created['items'] as $item)
                                    <div style="font-size:14px;color:#374151">{{ $item['group'] }}: {{ $item['text'] }}</div>
                                @endforeach
                                <a class="na-pill" style="align-self:flex-start" href="{{ $created['url'] }}">Review details first</a>
                            @endif
