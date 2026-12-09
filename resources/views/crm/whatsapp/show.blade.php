<x-layouts.crm :title="$campaign->name">
    <x-slot:breadcrumb><a href="{{ route('crm.whatsapp.index') }}" class="text-sm text-ink-soft hover:text-clay">← WhatsApp</a></x-slot:breadcrumb>
    <x-slot:actions>
        <a href="{{ route('crm.whatsapp.create', ['copy' => $campaign->id]) }}" class="btn-ghost">{{ __('Copiază') }}</a>
        @if ($campaign->isDraft())<a href="{{ route('crm.whatsapp.edit', $campaign) }}" class="btn-primary">{{ __('Editează') }}</a>@endif
    </x-slot:actions>
    <div class="grid gap-6 xl:grid-cols-3">
        <div class="space-y-6 xl:col-span-2">
            <div class="card card-pad">
                <p class="text-xs text-ink-soft">{{ __('Șablon') }}: <span class="font-mono">{{ $campaign->template_name }}</span> @if ($template)· {{ $template->category }}@endif</p>
                <div class="mt-4 grid gap-4 md:grid-cols-2">
                    @foreach (['ro' => '🇷🇴 RO', 'hu' => '🇭🇺 HU'] as $l => $label)
                        <div>
                            <p class="text-sm font-semibold">{{ $label }}</p>
                            <div class="mt-2 whitespace-pre-line rounded-2xl rounded-tl-sm bg-[#e7f8d8] p-4 text-sm text-ink shadow-sm">{{ $preview[$l] ?? __('Șablonul nu mai este aprobat în Meta.') }}</div>
                        </div>
                    @endforeach
                </div>
            </div>
            @if ($failed->isNotEmpty())
                <div class="card card-pad">
                    <h2 class="text-lg">{{ __('Netrimise') }} <span class="text-sm text-ink-soft">({{ __('din care fără WhatsApp') }}: {{ $noWhatsapp }})</span></h2>
                    <ul class="mt-2 space-y-1 text-xs">@foreach ($failed as $f)<li><span class="font-mono">+{{ $f->phone }}</span> {{ $f->name }} — <span class="text-ink-soft">{{ \Illuminate\Support\Str::limit((string) $f->error, 160) }}</span></li>@endforeach</ul>
                </div>
            @endif
        </div>
        <div class="space-y-6">
            <div class="card card-pad space-y-2">
                <div class="flex items-center justify-between"><h2 class="text-lg">{{ __('Status') }}</h2><span class="rounded-full bg-sand px-2.5 py-0.5 text-xs font-semibold">{{ $campaign->statusLabel() }}</span></div>
                <p class="text-sm">{{ \App\Services\WhatsApp\WhatsAppService::audienceLabels()[$campaign->audience] ?? $campaign->audience }}@if ($campaign->event)<br><span class="text-xs text-ink-soft">{{ $campaign->event->shortLabel() }}</span>@endif</p>
                <p class="font-display text-3xl">{{ $audienceCount }} <span class="text-base text-ink-soft">{{ __('numere') }}</span></p>
                <p class="text-xs text-ink-soft">RO: {{ $byLanguage['ro'] ?? 0 }} · HU: {{ $byLanguage['hu'] ?? 0 }}</p>
                @unless ($campaign->isDraft())
                    <p class="text-sm">{{ __('Trimise') }}: {{ $campaign->sent_count }} · {{ __('Livrate') }}: {{ $campaign->delivered_count }} · {{ __('Citite') }}: {{ $campaign->read_count }} · {{ __('Eșuate') }}: {{ $campaign->failed_count }}</p>
                @endunless
            </div>
            <form method="POST" action="{{ route('crm.whatsapp.test', $campaign) }}" class="card card-pad space-y-2">@csrf
                <h2 class="text-lg">{{ __('Test') }}</h2>
                <p class="text-xs text-ink-soft">{{ __('Primești mesajul pe WhatsApp la numărul din contul tău (:p).', ['p' => auth()->user()->phone ?: '—']) }}</p>
                <button class="btn-ghost btn-sm" @disabled(! $configured || ! auth()->user()->phone)>📱 {{ __('Trimite-mi testul') }}</button>
            </form>
            @if ($campaign->isDraft())
                <form method="POST" action="{{ route('crm.whatsapp.start', $campaign) }}" class="card card-pad space-y-2" onsubmit="return confirm('{{ __('Pornești trimiterea către :n numere?', ['n' => $audienceCount]) }}')">@csrf
                    <h2 class="text-lg">{{ __('Trimitere') }}</h2>
                    <p class="text-xs text-ink-soft">{{ __('Mesajele pleacă treptat, prin cron (maximum :h pe oră). Fiecare mesaj livrat se plătește la Meta.', ['h' => $hourlyLimit]) }}</p>
                    <button class="btn-primary" @disabled($audienceCount === 0 || ! $configured)>🚀 {{ __('Pornește trimiterea') }}</button>
                </form>
                <form method="POST" action="{{ route('crm.whatsapp.destroy', $campaign) }}" onsubmit="return confirm('{{ __('Ștergi ciorna?') }}')">@csrf @method('DELETE')<button class="text-xs text-red-700 hover:underline">{{ __('Șterge ciorna') }}</button></form>
            @elseif (in_array($campaign->status, ['sending', 'paused']))
                <div class="card card-pad flex flex-wrap gap-2">
                    <form method="POST" action="{{ route('crm.whatsapp.pause', $campaign) }}">@csrf<button class="btn-ghost btn-sm">{{ $campaign->status === 'paused' ? '▶ '.__('Reia') : '⏸ '.__('Oprește temporar') }}</button></form>
                    @if ($campaign->status === 'sending')<form method="POST" action="{{ route('crm.whatsapp.send-now') }}">@csrf<button class="btn-ghost btn-sm">⚡ {{ __('Trimite un lot acum') }}</button></form>@endif
                    <form method="POST" action="{{ route('crm.whatsapp.cancel', $campaign) }}" onsubmit="return confirm('{{ __('Anulezi campania? Mesajele netrimise nu mai pleacă.') }}')">@csrf<button class="btn-ghost btn-sm text-red-700">✕ {{ __('Anulează') }}</button></form>
                </div>
            @endif
        </div>
    </div>
</x-layouts.crm>
