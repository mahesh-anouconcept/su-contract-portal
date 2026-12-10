{{-- Every value is plain text, escaped by {{ }}. Colours were checked as #RRGGBB when read, and are never placed in a style attribute from raw input. --}}
<div class="space-y-4 rounded-lg bg-white p-6 text-sm shadow-sm ring-1 ring-gray-950/5">
    <p class="text-gray-600">
        @if ($brand->isCustom) This is how {{ $contractName }}’s portal looks to its people. @else {{ $contractName }} has no brand set, so its portal uses the Southern Uniforms brand. @endif
    </p>
    <dl class="grid gap-3 sm:grid-cols-2">
        <div><dt class="font-medium">Display name</dt><dd>{{ $brand->name }}</dd></div>
        <div>
            <dt class="font-medium">Primary colour</dt>
            <dd class="flex items-center gap-2">
                <span class="inline-block h-5 w-5 rounded ring-1 ring-gray-300" style="background-color: {{ $brand->primary }}"></span>{{ $brand->primary }}
            </dd>
        </div>
        <div>
            <dt class="font-medium">Accent colour</dt>
            <dd class="flex items-center gap-2">
                @if ($brand->accent)
                    <span class="inline-block h-5 w-5 rounded ring-1 ring-gray-300" style="background-color: {{ $brand->accent }}"></span>{{ $brand->accent }}
                @else Not set @endif
            </dd>
        </div>
        <div><dt class="font-medium">Help contact</dt><dd>@if ($brand->hasHelp()) {{ collect([$brand->helpName, $brand->helpEmail, $brand->helpPhone])->filter()->implode(' · ') }} @else Not set @endif</dd></div>
    </dl>
    <div>
        <p class="font-medium">Branded sign-in link</p>
        @if ($signInUrl)
            <p class="break-all text-xs">{{ $signInUrl }}</p>
            <p class="text-xs text-gray-600">Give this link to the client. Only people in this contract can sign in through it.</p>
        @else
            <p>Not created yet</p>
        @endif
    </div>
    <div>
        <p class="font-medium">Logo</p>
        @if ($logo)
            <img src="data:image/png;base64,{{ base64_encode($logo) }}" alt="Logo of {{ $brand->name }}" class="mt-2 max-h-20">
        @else
            <p>Not set</p>
        @endif
    </div>
</div>
