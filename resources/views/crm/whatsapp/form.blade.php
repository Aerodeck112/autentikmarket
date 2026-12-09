<x-layouts.crm :title="$campaign->exists ? __('Editează campania WhatsApp') : __('Campanie WhatsApp nouă')">
    <x-slot:breadcrumb><a href="{{ route('crm.whatsapp.index') }}" class="text-sm text-ink-soft hover:text-clay">← WhatsApp</a></x-slot:breadcrumb>
    @php
        $tplData = $templates->map(fn ($variants) => $variants->mapWithKeys(fn ($t) => [$t->shortLanguage() => ['body' => $t->body, 'params' => $t->params_count, 'category' => $t->category]]));
        $params = ['ro' => old('params_ro', $campaign->params['ro'] ?? ['{name}']), 'hu' => old('params_hu', $campaign->params['hu'] ?? ['{name}'])];
    @endphp
    <form method="POST" action="{{ $campaign->exists ? route('crm.whatsapp.update', $campaign) : route('crm.whatsapp.store') }}" class="grid gap-6 lg:grid-cols-3"
          x-data="{ tpl: @js(old('template_name', $campaign->template_name)), data: @js($tplData), audience: @js(old('audience', $campaign->audience)),
                    needsEvent: @js(collect(\App\Services\WhatsApp\WhatsAppService::AUDIENCES)->filter()->keys()->values()),
                    params: @js($params),
                    count(l) { return (this.data[this.tpl] && this.data[this.tpl][l]) ? this.data[this.tpl][l].params : 0 },
                    body(l) { const t = this.data[this.tpl] && (this.data[this.tpl][l] || this.data[this.tpl].ro); if (!t) return ''; return t.body.replace(/\{\{\s*(\d+)\s*\}\}/g, (m, n) => (this.params[l][n - 1] || (n == 1 ? '{name}' : m)).replace('{name}', 'Ana')) } }">
        @csrf @if ($campaign->exists) @method('PUT') @endif
        <div class="card card-pad space-y-4 lg:col-span-2">
            <x-input name="name" :label="__('Nume intern')" :value="$campaign->name" required />
            <div>
                <label class="field-label" for="template_name">{{ __('Șablon aprobat în Meta') }} <span class="text-clay">*</span></label>
                <select id="template_name" name="template_name" x-model="tpl" class="field-input" required>
                    <option value="">{{ __('Alege…') }}</option>
                    @foreach ($templates as $name => $variants)<option value="{{ $name }}">{{ $name }} ({{ $variants->pluck('language')->implode(', ') }} · {{ $variants->first()->category }})</option>@endforeach
                </select>
                @error('template_name')<p class="field-error">{{ $message }}</p>@enderror
                @if ($templates->isEmpty())<p class="field-help text-amber-700">{{ __('Nu există șabloane aprobate. Creați-le în Meta, apoi WhatsApp → Șabloane → Sincronizează.') }}</p>@endif
            </div>
            <div class="grid gap-4 md:grid-cols-2">
                @foreach (['ro' => '🇷🇴 Română', 'hu' => '🇭🇺 Magyar'] as $l => $label)
                    <div class="space-y-2">
                        <p class="text-sm font-semibold">{{ $label }}</p>
                        <template x-for="i in count('{{ $l }}')" :key="i">
                            <div>
                                <label class="field-label" x-text="'@{{' + i + '}}'"></label>
                                <input :name="'params_{{ $l }}[' + (i - 1) + ']'" x-model="params['{{ $l }}'][i - 1]" class="field-input" :placeholder="i === 1 ? '{name}' : ''">
                            </div>
                        </template>
                        <p x-show="!data[tpl] || !data[tpl]['{{ $l }}']" class="text-xs text-ink-soft">{{ __('Șablonul nu are variantă în această limbă: se trimite varianta în română.') }}</p>
                        <div class="whitespace-pre-line rounded-2xl bg-[#e7f8d8] p-3 text-sm text-ink" x-show="tpl" x-text="body('{{ $l }}')"></div>
                    </div>
                @endforeach
            </div>
            <p class="text-xs text-ink-soft">{{ __('{name} se înlocuiește cu prenumele destinatarului. Textul fix al mesajului este cel aprobat de Meta; aici completați doar valorile din acolade.') }}</p>
        </div>
        <div class="space-y-6">
            <div class="card card-pad space-y-4">
                <div>
                    <label class="field-label" for="audience">{{ __('Public') }} <span class="text-clay">*</span></label>
                    <select id="audience" name="audience" x-model="audience" class="field-input" required>
                        @foreach (\App\Services\WhatsApp\WhatsAppService::audienceLabels() as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach
                    </select>
                </div>
                <div x-show="needsEvent.includes(audience)" x-cloak>
                    <x-select name="event_id" :label="__('Ediția')" :options="$events" :value="$campaign->event_id" :placeholder="__('Alege ediția…')" />
                </div>
            </div>
            <button class="btn-primary btn-lg w-full">{{ __('Salvează ciorna') }}</button>
        </div>
    </form>
</x-layouts.crm>
