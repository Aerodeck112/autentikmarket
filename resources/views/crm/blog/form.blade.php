<x-layouts.crm :title="$post->exists ? __('Editează articolul') : __('Articol nou')">
    <x-slot:breadcrumb><a href="{{ route('crm.blog.index') }}" class="text-sm text-ink-soft hover:text-clay">← {{ __('Blog') }}</a></x-slot:breadcrumb>
    @if ($post->exists)
        <x-slot:actions>
            <x-status :status="$post->status" />
            <a href="{{ route('crm.blog.preview', [$post, 'lang' => 'ro']) }}" target="_blank" class="btn-ghost">👁 {{ __('Previzualizare') }}</a>
            <form method="POST" action="{{ route('crm.blog.status', $post) }}" class="flex gap-2">@csrf
                @if ($post->status->value === 'draft')<button name="status" value="review" class="btn-ghost">→ {{ __('Trimite la revizuire') }}</button>@endif
                @if ($post->status->value !== 'published')<button name="status" value="published" class="btn-accent" onclick="return confirm('{{ __('Publici articolul?') }}')">{{ __('Publică') }}</button>@endif
                @if ($post->status->value === 'published')<button name="status" value="draft" class="btn-ghost">{{ __('Retrage (ciornă)') }}</button><a href="{{ lroute('blog.show', $post->slug_ro, 'ro') }}" target="_blank" class="btn-ghost">↗</a>@endif
            </form>
        </x-slot:actions>
    @endif
    @if ($post->generated_by && $post->generated_by !== 'manual')<p class="mb-4 rounded-xl bg-amber-50 p-3 text-sm text-amber-900">{{ __('Draft generat automat — revizuiește textul (inclusiv secțiunile între paranteze pătrate) înainte de publicare.') }}</p>@endif
    @if ($post->exists && $post->status->value === 'published' && $post->published_at?->isFuture())
        <p class="mb-4 rounded-xl bg-sky-50 p-3 text-sm text-sky-900">🕑 {{ __('Programat: apare pe site la :d.', ['d' => $post->published_at->format('d.m.Y H:i')]) }}</p>
    @endif

    @php
        $labels = ['placeholder' => __('Scrie articolul aici…'), 'linkPrompt' => __('Adresa linkului (gol = elimină linkul):'), 'videoPrompt' => __('Link YouTube (ex. https://www.youtube.com/watch?v=…):'),
            'altPrompt' => __('Descrierea imaginii (pentru accesibilitate și Google), opțional:'), 'uploadError' => __('Imaginea nu a putut fi încărcată.')];
    @endphp
    <form method="POST" action="{{ $post->exists ? route('crm.blog.update', $post) : route('crm.blog.store') }}" enctype="multipart/form-data" class="space-y-6" x-data="{ lang: 'ro' }">
        @csrf @if ($post->exists) @method('PUT') @endif
        <div class="flex flex-wrap items-center gap-2">
            @foreach (['ro' => 'Română', 'hu' => 'Magyar'] as $l => $label)
                <button type="button" @click="lang = '{{ $l }}'" :class="lang === '{{ $l }}' ? 'chip chip-active' : 'chip'"><x-lang-badge :lang="$l" /> {{ $label }}</button>
            @endforeach
            <span class="text-xs text-ink-soft">{{ __('Completează ambele limbi; vizitatorii văd varianta din limba lor.') }}</span>
        </div>

        <div class="grid gap-6 xl:grid-cols-3">
            <div class="space-y-6 xl:col-span-2">
                @foreach (['ro', 'hu'] as $l)
                    <div class="card card-pad space-y-4" x-show="lang === '{{ $l }}'" @if ($l === 'hu') x-cloak @endif>
                        <x-input :name="'title_'.$l" :label="__('Titlu')" :value="$post->{'title_'.$l}" required />
                        <x-textarea :name="'excerpt_'.$l" :label="__('Rezumat (apare în listă și sub titlu)')" :value="$post->{'excerpt_'.$l}" rows="2" />
                        <div x-data="richEditor(@js(route('crm.blog.images')), @js($labels))" id="editor-{{ $l }}">
                            <div class="flex items-center justify-between">
                                <span class="field-label">{{ __('Conținut') }}</span>
                                @if ($l === 'hu')
                                    <button type="button" class="text-xs text-clay hover:underline" @click="if (confirm(@js(__('Înlocuiești textul HU cu cel din RO (ca bază pentru traducere)?')))) setHtml(Alpine.$data(document.getElementById('editor-ro')).html())">⧉ {{ __('Copiază din RO') }}</button>
                                @endif
                            </div>
                            <div class="overflow-hidden rounded-2xl border border-line bg-white">
                                <div class="flex flex-wrap items-center gap-0.5 border-b border-line bg-cream/60 p-1.5" x-show="ready">
                                    <button type="button" @mousedown.prevent class="rte-btn" :class="is('heading', { level: 2 }) && 'rte-btn-on'" @click="cmd('toggleHeading', { level: 2 })" title="{{ __('Titlu de secțiune') }}">H2</button>
                                    <button type="button" @mousedown.prevent class="rte-btn" :class="is('heading', { level: 3 }) && 'rte-btn-on'" @click="cmd('toggleHeading', { level: 3 })" title="{{ __('Subtitlu') }}">H3</button>
                                    <span class="mx-1 h-5 w-px bg-line"></span>
                                    <button type="button" @mousedown.prevent class="rte-btn font-bold" :class="is('bold') && 'rte-btn-on'" @click="cmd('toggleBold')" title="{{ __('Îngroșat') }}">B</button>
                                    <button type="button" @mousedown.prevent class="rte-btn italic" :class="is('italic') && 'rte-btn-on'" @click="cmd('toggleItalic')" title="{{ __('Cursiv') }}">I</button>
                                    <button type="button" @mousedown.prevent class="rte-btn line-through" :class="is('strike') && 'rte-btn-on'" @click="cmd('toggleStrike')" title="{{ __('Tăiat') }}">S</button>
                                    <span class="mx-1 h-5 w-px bg-line"></span>
                                    <button type="button" @mousedown.prevent class="rte-btn" :class="is('bulletList') && 'rte-btn-on'" @click="cmd('toggleBulletList')" title="{{ __('Listă cu buline') }}">• ≡</button>
                                    <button type="button" @mousedown.prevent class="rte-btn" :class="is('orderedList') && 'rte-btn-on'" @click="cmd('toggleOrderedList')" title="{{ __('Listă numerotată') }}">1. ≡</button>
                                    <button type="button" @mousedown.prevent class="rte-btn" :class="is('blockquote') && 'rte-btn-on'" @click="cmd('toggleBlockquote')" title="{{ __('Citat') }}">❝</button>
                                    <button type="button" @mousedown.prevent class="rte-btn" @click="cmd('setHorizontalRule')" title="{{ __('Linie despărțitoare') }}">—</button>
                                    <span class="mx-1 h-5 w-px bg-line"></span>
                                    <button type="button" @mousedown.prevent class="rte-btn" :class="is({ textAlign: 'center' }) && 'rte-btn-on'" @click="is({ textAlign: 'center' }) ? cmd('unsetTextAlign') : cmd('setTextAlign', 'center')" title="{{ __('Centrat') }}">⇔</button>
                                    <button type="button" @mousedown.prevent class="rte-btn" :class="is('link') && 'rte-btn-on'" @click="link()" title="{{ __('Link') }}">🔗</button>
                                    <label class="rte-btn cursor-pointer" title="{{ __('Imagine în text') }}">🖼<input type="file" accept="image/*" class="hidden" @change="image($event)"></label>
                                    <button type="button" @mousedown.prevent class="rte-btn" @click="video()" title="{{ __('Video YouTube') }}">▶</button>
                                    <span class="mx-1 h-5 w-px bg-line"></span>
                                    <button type="button" @mousedown.prevent class="rte-btn" @click="cmd('undo')" title="{{ __('Anulează') }}">↶</button>
                                    <button type="button" @mousedown.prevent class="rte-btn" @click="cmd('redo')" title="{{ __('Refă') }}">↷</button>
                                    <span x-show="uploading" class="ml-2 text-xs text-ink-soft">{{ __('Se încarcă imaginea…') }}</span>
                                </div>
                                <div x-ref="editor"></div>
                                <p x-show="!ready" class="p-4 text-sm text-ink-soft">{{ __('Se încarcă editorul…') }}</p>
                            </div>
                            <textarea x-ref="input" name="body_{{ $l }}" class="hidden">{{ old('body_'.$l, \App\Support\RichText::forEditor($post->{'body_'.$l})) }}</textarea>
                            @error('body_'.$l)<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        @if ($l === 'hu')
                            <button type="button" class="text-xs text-clay hover:underline" @click="['title', 'excerpt'].forEach(f => { const ro = document.querySelector('[name=' + f + '_ro]'), hu = document.querySelector('[name=' + f + '_hu]'); if (ro && hu && !hu.value) hu.value = ro.value })">⧉ {{ __('Copiază titlul și rezumatul din RO (doar câmpurile goale)') }}</button>
                        @endif
                        <details class="rounded-xl border border-line p-3">
                            <summary class="cursor-pointer text-sm font-semibold">{{ __('Adresă și SEO (opțional)') }}</summary>
                            <div class="mt-3 space-y-3">
                                <x-input :name="'slug_'.$l" :label="__('Adresa articolului (slug)')" :value="$post->{'slug_'.$l}" :help="__('Gol = generat automat din titlu.')" />
                                <x-input :name="'meta_title_'.$l" :label="__('Titlu în Google')" :value="$post->{'meta_title_'.$l}" />
                                <x-input :name="'meta_description_'.$l" :label="__('Descriere în Google')" :value="$post->{'meta_description_'.$l}" />
                            </div>
                        </details>
                    </div>
                @endforeach
            </div>

            <div class="space-y-6">
                <div class="card card-pad space-y-4">
                    <h2 class="text-lg">{{ __('Publicare') }}</h2>
                    <x-input name="publish_at" type="datetime-local" :label="__('Data publicării')" :value="$post->published_at?->format('Y-m-d\TH:i')" :help="__('În viitor = articol programat: apare singur pe site la data aleasă (după „Publică”). Gol = acum, la publicare.')" />
                    <x-checkbox name="is_featured" :label="__('Articol evidențiat')" :checked="(bool) $post->is_featured" :help="__('Apare primul pe pagina Blog și pe prima pagină a site-ului.')" />
                    <x-input name="tags" :label="__('Etichete')" :value="$post->tags" :help="__('Separate prin virgulă, ex.: rețete, producători, noutăți.')" />
                    <x-select name="event_id" :label="__('Eveniment asociat')" :options="$events->mapWithKeys(fn ($e) => [$e->id => $e->title_ro.' · '.$e->event_date->format('d.m.Y')])->all()" :value="$post->event_id" placeholder="—" :help="__('Fără galerie proprie, articolul arată fotografiile evenimentului.')" />
                </div>
                <div class="card card-pad space-y-3">
                    <h2 class="text-lg">{{ __('Imagine copertă') }}</h2>
                    @if ($post->coverUrl())<img src="{{ $post->coverUrl() }}" alt="" class="h-40 w-full rounded-xl object-cover"><x-checkbox name="remove_cover" :label="__('Șterge coperta')" />@endif
                    <x-input name="cover" type="file" :label="$post->coverUrl() ? __('Înlocuiește') : __('Alege imaginea')" accept="image/*" />
                </div>
                <button class="btn-primary btn-lg w-full">{{ __('Salvează') }}</button>
                @unless ($post->exists)<p class="text-center text-xs text-ink-soft">{{ __('După salvare poți adăuga galeria de fotografii și poți previzualiza articolul.') }}</p>@endunless
            </div>
        </div>
    </form>

    @if ($post->exists)
        <div class="mt-8 grid gap-6 xl:grid-cols-3">
            <div class="card card-pad space-y-4 xl:col-span-2">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-lg">{{ __('Galerie foto') }} <span class="text-sm text-ink-soft">({{ $post->photos->count() }})</span></h2>
                    <form method="POST" action="{{ route('crm.blog.photos', $post) }}" enctype="multipart/form-data" class="flex flex-wrap items-center gap-2">@csrf
                        <input type="file" name="photos[]" multiple accept="image/*" required class="text-sm">
                        <button class="btn-ghost btn-sm">{{ __('Adaugă fotografiile') }}</button>
                    </form>
                </div>
                @error('photos')<p class="field-error">{{ $message }}</p>@enderror
                <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
                    @forelse ($post->photos as $photo)
                        <div class="space-y-1">
                            <img src="{{ $photo->url() }}" alt="" class="aspect-[4/3] w-full rounded-xl object-cover">
                            <form method="POST" action="{{ route('crm.blog.photos.update', [$post, $photo]) }}" class="space-y-1">@csrf @method('PUT')
                                <input name="caption_ro" value="{{ $photo->caption_ro }}" placeholder="{{ __('Descriere RO') }}" class="field-input !py-1 text-xs">
                                <input name="caption_hu" value="{{ $photo->caption_hu }}" placeholder="{{ __('Descriere HU') }}" class="field-input !py-1 text-xs">
                                <button class="text-xs text-clay hover:underline">{{ __('Salvează') }}</button>
                            </form>
                            <form method="POST" action="{{ route('crm.blog.photos.destroy', [$post, $photo]) }}" onsubmit="return confirm('{{ __('Ștergi fotografia?') }}')">@csrf @method('DELETE')<button class="text-xs text-red-700 hover:underline">{{ __('Șterge') }}</button></form>
                        </div>
                    @empty
                        <p class="col-span-full text-sm text-ink-soft">{{ __('Nicio fotografie. Poți selecta mai multe deodată.') }}</p>
                    @endforelse
                </div>
            </div>
            <div class="card card-pad space-y-3 text-sm">
                <h2 class="text-lg">{{ __('Alte acțiuni') }}</h2>
                <a href="{{ route('crm.blog.preview', [$post, 'lang' => 'hu']) }}" target="_blank" class="btn-ghost btn-sm w-full">👁 {{ __('Previzualizare HU') }}</a>
                <form method="POST" action="{{ route('crm.blog.duplicate', $post) }}">@csrf<button class="btn-ghost btn-sm w-full">⧉ {{ __('Duplică articolul') }}</button></form>
                <form method="POST" action="{{ route('crm.blog.destroy', $post) }}" onsubmit="return confirm('{{ __('Ștergi definitiv articolul și fotografiile lui?') }}')">@csrf @method('DELETE')<button class="btn-ghost btn-sm w-full text-red-700">🗑 {{ __('Șterge articolul') }}</button></form>
                @if ($post->author)<p class="text-xs text-ink-soft">{{ __('Autor') }}: {{ $post->author->name }} · {{ $post->created_at->format('d.m.Y') }}</p>@endif
            </div>
        </div>
    @endif
</x-layouts.crm>
