@props(['shell', 'active' => '', 'activeKind' => 'contract'])
{{-- The Contract builder's secondary panel (title, search, contracts, components by stage) and the room for the page beside it. Names are shown as text only. --}}
<style>
    .cb{--p:var(--navy-500,#4b48a0);--pl:var(--navy-50,#eeeef8);--ink:#32324d;--mute:#666687;--line:#eaeaef;--bg:#f6f6f9;display:grid;grid-template-columns:300px minmax(0,1fr);margin:-2rem;min-height:calc(100vh - 4rem);color:var(--ink);font-size:14px;line-height:1.45}
    .cb *{box-sizing:border-box}
    .cb button{font-family:inherit}
    .cb-nav{background:#fff;border-right:1px solid var(--line);padding:22px 18px;overflow:auto}
    .cb-nav h2{margin:0 0 18px;font-size:18px;font-weight:700;color:var(--ink)}
    .cb-search{width:100%;padding:8px 12px;border:1px solid #dcdce4;border-radius:4px;font:inherit;margin-bottom:6px;background:#fff;color:var(--ink)}
    .cb-search:focus{outline:2px solid var(--p);outline-offset:-1px}
    .cb-sec{display:flex;justify-content:space-between;align-items:center;font-size:11px;font-weight:700;letter-spacing:.06em;color:var(--mute);margin:18px 4px 6px}
    .cb-sec button{width:24px;height:24px;border:0;background:none;color:#8e8ea9;cursor:pointer;display:grid;place-items:center;border-radius:4px;padding:0}
    .cb-sec button:hover:not(:disabled),.cb-sec button:focus-visible{color:var(--p);background:var(--pl);outline:0}
    .cb-sec button:disabled{opacity:.45;cursor:not-allowed}
    .cb-it{display:block;padding:7px 12px;border-radius:4px;color:var(--ink);text-decoration:none}
    .cb-it:hover{background:var(--bg)}
    .cb-it.on{background:var(--pl);color:var(--p);font-weight:600}
    .cb-cat{padding:8px 4px 2px;color:var(--ink);font-weight:600;font-size:13px}
    .cb-sub{padding-left:12px}
    .cb-main{background:var(--bg);padding:36px 48px;min-width:0}
    .cb-i{width:16px;height:16px;fill:none;stroke:currentColor;stroke-width:1.5;flex:none}
    .cb-modal{position:fixed;inset:0;background:rgba(33,33,52,.5);display:grid;place-items:center;z-index:60}
    .cb-box{background:#fff;border-radius:4px;width:640px;max-width:95vw;max-height:92vh;overflow:auto;box-shadow:0 20px 60px rgba(0,0,0,.25)}
    .cb-bh{display:flex;align-items:center;gap:10px;padding:16px 24px;background:var(--bg);border-bottom:1px solid var(--line);font-weight:700}
    .cb-bh .x{margin-left:auto}
    .cb-bb{padding:24px}
    .cb-bf{display:flex;justify-content:space-between;align-items:center;gap:8px;padding:16px 24px;border-top:1px solid var(--line)}
    .cb-btn{border:1px solid #dcdce4;background:#fff;border-radius:4px;padding:8px 14px;font:inherit;font-weight:600;cursor:pointer;color:var(--ink);display:inline-flex;align-items:center;gap:6px}
    .cb-btn:hover:not(:disabled){border-color:var(--p);color:var(--p)}
    .cb-btn:disabled{opacity:.5;cursor:not-allowed}
    .cb-btn.p{background:var(--pl);color:var(--p);border-color:#d9d8ff}
    .cb-btn.s{background:var(--p);color:#fff;border-color:var(--p)}
    .cb-btn.s:hover:not(:disabled){color:#fff;filter:brightness(1.1)}
    .cb-btn.x{padding:6px;border-color:transparent;background:none}
    .cb label.l{display:block;font-weight:600;font-size:12px;margin:0 0 6px}
    .cb input[type=text],.cb select,.cb textarea{width:100%;padding:9px 12px;border:1px solid #dcdce4;border-radius:4px;font:inherit;margin-bottom:16px;background:#fff;color:var(--ink)}
    .cb input[type=text]:focus,.cb select:focus,.cb textarea:focus{outline:2px solid var(--p);outline-offset:-1px}
    .cb input[readonly],.cb textarea[readonly]{background:#fafafc;color:var(--mute)}
    .cb .ck{display:flex;gap:8px;align-items:center;font-weight:400;font-size:14px;margin-bottom:12px;cursor:pointer}
    .cb .err{color:#b42318;font-size:12px;margin:0 0 12px}
    .cb .tip{display:inline-grid;place-items:center;color:#8e8ea9;cursor:help;vertical-align:middle}
    .cb .tip .cb-i{width:15px;height:15px}
    .cb [x-cloak]{display:none !important}
    .cb-toast{position:fixed;bottom:16px;left:50%;transform:translateX(-50%);background:#1d1d2b;color:#fff;padding:9px 14px;border-radius:6px;z-index:80;font-weight:500}
    .cb-toast.bad{background:#b42318}
    @media (max-width:1100px){.cb{grid-template-columns:1fr}.cb-nav{max-height:260px}.cb-main{padding:24px}}
</style>

<x-contract-builder.sprite />

<div class="cb" x-data="{
        q: '',
        newOpen: false, newName: '', newError: '', newBusy: false,
        m(name) { return this.q.trim() === '' || name.toLowerCase().includes(this.q.trim().toLowerCase()); },
        async createComponent() {
            this.newBusy = true; this.newError = '';
            const res = await $wire.createComponent(this.newName);
            this.newBusy = false;
            if (res.ok) { window.location.href = res.url; } else { this.newError = res.message; }
        },
    }" @keydown.escape.window="newOpen = false">
    <aside class="cb-nav" aria-label="Contracts and components">
        <h2>{{ $shell['title'] }}</h2>
        <input class="cb-search" type="search" placeholder="Search" x-model="q" aria-label="Search contracts and components">

        <div class="cb-sec">CONTRACTS
            <button type="button" disabled title="Coming later" aria-label="New contract (coming later)"><svg class="cb-i"><use href="#cb-plus"/></svg></button>
        </div>
        @forelse ($shell['contracts'] as $contract)
            <a class="cb-it {{ $activeKind === 'contract' && $active === $contract['slug'] ? 'on' : '' }}" href="{{ $contract['url'] }}" x-show="m(@js($contract['name']))">{{ $contract['name'] }}</a>
        @empty
            <div class="cb-it" style="color:var(--mute)">No contracts yet</div>
        @endforelse

        <div class="cb-sec">COMPONENTS
            <button type="button" @disabled(! $shell['canCreateComponent']) @click="newOpen = true; newName = ''; newError = ''; $nextTick(() => $refs.newName.focus())"
                    title="{{ $shell['canCreateComponent'] ? 'New component' : 'You can’t change the library' }}" aria-label="New component"><svg class="cb-i"><use href="#cb-plus"/></svg></button>
        </div>
        @foreach ($shell['stages'] as $stage)
            <div x-show="@js(array_column($stage['items'], 'name')).some(n => m(n))">
                <div class="cb-cat">{{ $stage['name'] }}</div>
                <div class="cb-sub">
                    @foreach ($stage['items'] as $item)
                        <a class="cb-it {{ $activeKind === 'component' && $active === $item['slug'] ? 'on' : '' }}" href="{{ $item['url'] }}" x-show="m(@js($item['name']))">{{ $item['name'] }}</a>
                    @endforeach
                </div>
            </div>
        @endforeach
    </aside>

    <main class="cb-main">
        {{ $slot }}
    </main>

    <div class="cb-modal" x-show="newOpen" x-cloak @click.self="newOpen = false">
        <form class="cb-box" style="width:440px" role="dialog" aria-modal="true" aria-labelledby="cb-new-title" @submit.prevent="createComponent()">
            <div class="cb-bh"><span id="cb-new-title">New component</span><button type="button" class="cb-btn x" @click="newOpen = false" aria-label="Close"><svg class="cb-i"><use href="#cb-close"/></svg></button></div>
            <div class="cb-bb">
                <label class="l" for="cb-new-name">Name</label>
                <input type="text" id="cb-new-name" x-ref="newName" x-model="newName" maxlength="60" placeholder="e.g. Uniform sizes">
                <p class="err" x-show="newError" x-text="newError" role="alert"></p>
            </div>
            <div class="cb-bf"><button type="button" class="cb-btn" @click="newOpen = false">Cancel</button><button type="submit" class="cb-btn s" :disabled="newBusy">Create</button></div>
        </form>
    </div>
</div>
