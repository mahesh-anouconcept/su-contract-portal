@php($state = $getRecord()->state)
<span class="pt-status pt-status--{{ ['gray' => 'neutral', 'warning' => 'warning', 'info' => 'info', 'primary' => 'teal', 'success' => 'success', 'danger' => 'danger'][$state->color()] ?? 'neutral' }}"><span class="pt-status__dot"></span>{{ $state->label() }}</span>
