<div class="px-6 py-4 text-center text-xs text-gray-500">
    @if ($brand->hasHelp())
        <p>
            Need help?
            @if ($brand->helpName) <span>{{ $brand->helpName }}</span> @endif
            @if ($brand->helpEmail) <a href="mailto:{{ str_replace('%40', '@', rawurlencode($brand->helpEmail)) }}" class="underline">{{ $brand->helpEmail }}</a> @endif
            @if ($brand->helpPhone) <span>{{ $brand->helpPhone }}</span> @endif
        </p>
    @endif
    @if ($brand->isCustom)
        <p>Supplied by Southern Uniforms</p>
    @endif
</div>
