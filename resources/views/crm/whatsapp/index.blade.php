<x-layouts.crm :title="'WhatsApp'">
    <x-slot:actions>
        @if ($configured && $templates->where('status', 'APPROVED')->isNotEmpty())<a href="{{ route('crm.whatsapp.create') }}" class="btn-primary">+ {{ __('Campanie WhatsApp') }}</a>@endif
    </x-slot:actions>

    @unless ($configured)
        <div class="mb-6 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
            <p class="font-semibold">{{ __('WhatsApp nu este încă legat de contul vostru Meta.') }}</p>
            <p class="mt-1">{{ __('Completați datele din tabul „Setări” (instrucțiunile sunt acolo). Până atunci, butoanele WhatsApp din fișe deschid conversația din telefonul vostru.') }}</p>
        </div>
    @endunless

    <div class="mb-5 flex flex-wrap gap-2">
        @foreach (['campaigns' => __('Campanii'), 'inbox' => __('Mesaje primite').($unhandled ? " ({$unhandled})" : ''), 'templates' => __('Șabloane'), 'settings' => __('Setări')] as $k => $label)
            @if ($k !== 'settings' || auth()->user()->can('settings.manage'))
                <a href="{{ route('crm.whatsapp.index', ['tab' => $k]) }}" @class(['chip', 'chip-active' => $tab === $k])>{{ $label }}</a>
            @endif
        @endforeach
    </div>

    @if ($tab === 'campaigns')
        <div class="grid gap-6 xl:grid-cols-3">
            <div class="card overflow-x-auto xl:col-span-2">
                <table class="table-crm">
                    <thead><tr><th>{{ __('Campanie') }}</th><th>{{ __('Public') }}</th><th>{{ __('Status') }}</th><th class="text-right">{{ __('Livrate / citite') }}</th></tr></thead>
                    <tbody>
                    @forelse ($campaigns as $c)
                        <tr>
                            <td><a href="{{ route('crm.whatsapp.show', $c) }}" class="font-medium hover:text-clay">{{ $c->name }}</a><p class="text-xs text-ink-soft">{{ $c->template_name }} · {{ $c->created_at->format('d.m.Y') }}</p></td>
                            <td class="text-sm">{{ \App\Services\WhatsApp\WhatsAppService::audienceLabels()[$c->audience] ?? $c->audience }}@if ($c->event)<p class="text-xs text-ink-soft">{{ $c->event->shortLabel() }}</p>@endif</td>
                            <td><span class="rounded-full bg-sand px-2.5 py-0.5 text-xs font-semibold">{{ $c->statusLabel() }}</span></td>
                            <td class="text-right text-sm">@if ($c->recipients_count){{ $c->delivered_count }} / {{ $c->read_count }} <span class="text-ink-soft">({{ $c->recipients_count }})</span>@else — @endif</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-center text-ink-soft">{{ __('Nicio campanie WhatsApp încă.') }}</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            <div class="card card-pad space-y-2 text-sm">
                <h2 class="text-lg">{{ __('Cine primește') }}</h2>
                <p><span class="font-display text-2xl">{{ $consenting }}</span> {{ __('cumpărători au acceptat mesaje WhatsApp') }}</p>
                <p class="text-ink-soft">{{ $invalid }} {{ __('numere marcate „fără WhatsApp” (aflat la trimitere) — sunt excluse automat.') }}</p>
                <ul class="list-disc space-y-1 pl-5 text-xs text-ink-soft">
                    <li>{{ __('Meta permite mesaje de marketing doar din șabloane aprobate și doar către persoane care au acceptat să primească mesaje WhatsApp.') }}</li>
                    <li>{{ __('Acordul se dă din contul clientului, la înscriere sau îl bifați voi în CRM, când persoana l-a dat (ex. pe formularul de la târg).') }}</li>
                    <li>{{ __('Cine răspunde „STOP” e scos automat din listă.') }}</li>
                    <li>{{ __('Meta taxează fiecare mesaj de marketing livrat (tarif pe țară, în contul Meta).') }}</li>
                </ul>
            </div>
        </div>
        {{ $campaigns->appends(['tab' => 'campaigns'])->links() }}

    @elseif ($tab === 'inbox')
        <div class="space-y-3">
            @forelse ($inbox->groupBy('phone') as $phone => $msgs)
                @php $last = $msgs->first(); $open = $last->created_at->gt(now()->subHours(24)); @endphp
                <div @class(['card card-pad', 'ring-2 ring-honey/60' => $msgs->whereNull('handled_at')->isNotEmpty()])>
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <p class="font-semibold">{{ $last->name ?: '+'.$phone }} <span class="text-xs font-normal text-ink-soft">+{{ $phone }}</span>
                            @if ($last->user)<a href="{{ route('crm.visitors.show', $last->user) }}" class="text-xs text-clay hover:underline">{{ __('fișa') }}</a>@endif
                            @if ($last->producer)<a href="{{ route('crm.producers.show', $last->producer) }}" class="text-xs text-clay hover:underline">{{ $last->producer->brand_name }}</a>@endif
                        </p>
                        <span class="text-xs text-ink-soft">{{ $last->created_at->format('d.m.Y H:i') }}</span>
                    </div>
                    <ul class="mt-2 space-y-1 text-sm">@foreach ($msgs->take(5)->reverse() as $m)<li class="rounded-xl bg-cream px-3 py-1.5">{{ $m->body }}</li>@endforeach</ul>
                    @if ($open)
                        <form method="POST" action="{{ route('crm.whatsapp.reply') }}" class="mt-3 flex gap-2">@csrf
                            <input type="hidden" name="phone" value="{{ $phone }}">
                            <input name="text" required maxlength="4000" class="field-input flex-1" placeholder="{{ __('Răspuns (în fereastra de 24 de ore)…') }}">
                            <button class="btn-primary btn-sm">{{ __('Trimite') }}</button>
                        </form>
                    @else
                        <p class="mt-2 text-xs text-ink-soft">{{ __('Au trecut peste 24 de ore: se poate răspunde doar cu un șablon aprobat (campanie) sau din telefon.') }}</p>
                    @endif
                    @if ($msgs->whereNull('handled_at')->isNotEmpty())
                        <form method="POST" action="{{ route('crm.whatsapp.handled', $last) }}" class="mt-2">@csrf<button class="text-xs text-ink-soft hover:underline">✓ {{ __('Marchează ca rezolvat') }}</button></form>
                    @endif
                </div>
            @empty
                <x-empty :title="__('Niciun mesaj primit')" :text="__('Răspunsurile clienților la mesajele WhatsApp apar aici (după configurarea webhook-ului).')" />
            @endforelse
        </div>

    @elseif ($tab === 'templates')
        <div class="card card-pad mb-4 flex flex-wrap items-center justify-between gap-3 text-sm">
            <p class="text-ink-soft">{{ __('Șabloanele se creează și se aprobă în Meta (WhatsApp Manager → Șabloane de mesaje), câte o variantă în română (ro) și una în maghiară (hu), cu același nume. Aici doar le aduceți.') }}</p>
            <form method="POST" action="{{ route('crm.whatsapp.templates.sync') }}">@csrf<button class="btn-ghost btn-sm" @disabled(! $configured)>⟳ {{ __('Sincronizează din Meta') }}</button></form>
        </div>
        <div class="card overflow-x-auto">
            <table class="table-crm">
                <thead><tr><th>{{ __('Nume') }}</th><th>{{ __('Limbă') }}</th><th>{{ __('Categorie') }}</th><th>{{ __('Status') }}</th><th>{{ __('Text') }}</th></tr></thead>
                <tbody>
                @forelse ($templates as $t)
                    <tr>
                        <td class="font-mono text-xs">{{ $t->name }}</td><td>{{ $t->language }}</td><td class="text-xs">{{ $t->category }}</td>
                        <td><span @class(['rounded-full px-2 py-0.5 text-xs font-semibold', 'bg-emerald-50 text-emerald-800' => $t->status === 'APPROVED', 'bg-sand' => $t->status !== 'APPROVED'])>{{ $t->status }}</span></td>
                        <td class="max-w-md text-xs text-ink-soft">{{ \Illuminate\Support\Str::limit($t->body, 160) }}@if ($t->header_format && $t->header_format !== 'TEXT')<p class="text-amber-700">{{ __('Antet :f: nu este folosit de campanii (alegeți șabloane fără imagine în antet).', ['f' => $t->header_format]) }}</p>@endif</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-center text-ink-soft">{{ __('Niciun șablon sincronizat.') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>

    @else
        <div class="grid gap-6 xl:grid-cols-2">
            <form method="POST" action="{{ route('crm.whatsapp.settings') }}" class="card card-pad space-y-4">@csrf @method('PUT')
                <h2 class="text-lg">{{ __('Legătura cu Meta (WhatsApp Cloud API)') }}</h2>
                <x-input name="phone_number_id" :label="__('Phone Number ID')" :value="setting('whatsapp.phone_number_id')" inputmode="numeric" />
                <x-input name="waba_id" :label="__('WhatsApp Business Account ID')" :value="setting('whatsapp.waba_id')" inputmode="numeric" />
                <x-input name="token" type="password" :label="__('Token de acces permanent (System User)')" autocomplete="off" :placeholder="\App\Services\WhatsApp\WhatsAppClient::secret('token') ? '•••••••• '.__('(salvat — lasă gol ca să rămână)') : ''" />
                <x-input name="app_secret" type="password" :label="__('App Secret (pentru verificarea webhook-ului)')" autocomplete="off" :placeholder="\App\Services\WhatsApp\WhatsAppClient::secret('app_secret') ? '•••••••• '.__('(salvat — lasă gol ca să rămână)') : ''" />
                <div class="grid grid-cols-2 gap-3">
                    <x-input name="api_version" :label="__('Versiune Graph API')" :value="setting('whatsapp.api_version', 'v23.0')" required />
                    <x-input name="hourly_limit" type="number" min="10" :label="__('Mesaje pe oră')" :value="setting('whatsapp.hourly_limit', 100)" required />
                </div>
                <x-checkbox name="use_mm_api" :label="__('Trimite marketingul prin Marketing Messages API')" :checked="setting('whatsapp.use_mm_api') === '1'"
                            :help="__('Meta oprește marketingul pe Cloud API în octombrie 2027 (conturile noi din aprilie 2027 nu îl mai au). Bifați după ce ați activat Marketing Messages API în WhatsApp Manager.')" />
                <div class="flex flex-wrap gap-2">
                    <button class="btn-primary">{{ __('Salvează') }}</button>
                </div>
            </form>
            <div class="space-y-6">
                <form method="POST" action="{{ route('crm.whatsapp.settings.test') }}" class="card card-pad space-y-2 text-sm">@csrf
                    <h2 class="text-lg">{{ __('Verificare') }}</h2>
                    <p class="text-ink-soft">{{ __('Verifică token-ul și numărul (numele afișat și calitatea numărului în Meta).') }}</p>
                    <button class="btn-ghost btn-sm" @disabled(! $configured)>{{ __('Testează conexiunea') }}</button>
                </form>
                <div class="card card-pad space-y-2 text-sm">
                    <h2 class="text-lg">{{ __('Webhook (statusuri și mesaje primite)') }}</h2>
                    <p class="text-ink-soft">{{ __('În Meta for Developers → aplicația voastră → WhatsApp → Configuration → Webhook:') }}</p>
                    <p>{{ __('Callback URL') }}: <code class="break-all rounded bg-cream px-1.5 py-0.5 text-xs">{{ route('webhooks.whatsapp') }}</code></p>
                    <p>{{ __('Verify token') }}: <code class="break-all rounded bg-cream px-1.5 py-0.5 text-xs">{{ setting('whatsapp.verify_token') }}</code></p>
                    <p class="text-ink-soft">{{ __('Abonați câmpul „messages”. Fără webhook, mesajele pleacă, dar nu vedeți livrările, citirile, răspunsurile și numerele fără WhatsApp.') }}</p>
                </div>
                <div class="card card-pad space-y-2 text-sm">
                    <h2 class="text-lg">{{ __('Ce trebuie făcut o singură dată în Meta') }}</h2>
                    <ol class="list-decimal space-y-1 pl-5 text-ink-soft">
                        <li>{{ __('Cont Meta Business verificat (business.facebook.com) și o aplicație de tip Business în developers.facebook.com, cu produsul WhatsApp.') }}</li>
                        <li>{{ __('Un număr de telefon dedicat, adăugat în WhatsApp Manager (nu poate fi folosit în același timp în aplicația WhatsApp obișnuită).') }}</li>
                        <li>{{ __('Metodă de plată în contul WhatsApp Business (mesajele de marketing se plătesc la Meta).') }}</li>
                        <li>{{ __('Un System User cu token permanent, cu permisiunile whatsapp_business_messaging și whatsapp_business_management.') }}</li>
                        <li>{{ __('Șabloane de mesaj (categoria Marketing) în română și maghiară, aprobate de Meta.') }}</li>
                    </ol>
                </div>
            </div>
        </div>
    @endif
</x-layouts.crm>
