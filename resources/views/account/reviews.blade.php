<x-layouts.app :title="__('Recenziile mele')">
    <h1 class="text-3xl sm:text-4xl">{{ __('Recenziile mele') }}</h1>
    <p class="mt-2 max-w-2xl text-ink-soft">{{ __('Spune-le celorlalți cum ți s-au părut produsele cumpărate la târg. Recenziile apar pe pagina producătorului după o scurtă verificare.') }}</p>
    @if ($events->isNotEmpty())
        <div class="card card-pad mt-8">
            <h2 class="text-xl">{{ __('Cum ți s-a părut târgul?') }}</h2>
            @foreach ($events as $e)
                <div class="mt-3 flex items-center justify-between border-t border-line pt-3">
                    <span>{{ $e->editionLabel() ?? $e->t('title') }} <span class="text-sm text-ink-soft">· {{ format_date_local($e->event_date) }} · {{ $e->localizedCity() }}</span></span>
                    <a href="{{ route('account.reviews.event', $e) }}" class="btn-accent btn-sm">★ {{ __('Evaluează târgul') }}</a>
                </div>
            @endforeach
        </div>
    @endif
    @if ($pending->isNotEmpty())
        <div class="card card-pad mt-8">
            <h2 class="text-xl">{{ __('Așteaptă recenzia ta') }} <span class="text-base text-ink-soft">({{ $pending->count() }})</span></h2>
            @foreach ($pending as $i)
                <div class="mt-3 flex items-center justify-between border-t border-line pt-3">
                    <span>{{ $i->producer->brand_name }} <span class="text-sm text-ink-soft">· {{ format_date_local($i->event->event_date) }}</span></span>
                    <a href="{{ URL::temporarySignedRoute('reviews.create', now()->addDays(7), ['interaction' => $i->id]) }}" class="btn-accent btn-sm">{{ __('Scrie recenzia') }}</a>
                </div>
            @endforeach
        </div>
    @endif
    @if ($claimable)
        <form method="POST" action="{{ route('account.reviews.claim') }}" class="card card-pad mt-6 space-y-3"
              x-data="{ ev: '', map: @js(collect($claimable)->map(fn ($e) => collect($e['producers'])->map(fn ($n, $id) => ['id' => $id, 'name' => $n])->values())) }">@csrf
            <h2 class="text-xl">{{ __('Ai cumpărat și de la alt producător?') }}</h2>
            <p class="text-sm text-ink-soft">{{ __('Alege târgul la care ai fost și producătorul — apoi scrii recenzia.') }}</p>
            <div class="grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                <div>
                    <label class="field-label" for="claim_event">{{ __('Târgul') }}</label>
                    <select id="claim_event" name="event_id" x-model="ev" class="field-input" required>
                        <option value="">{{ __('Alege…') }}</option>
                        @foreach ($claimable as $id => $e)<option value="{{ $id }}">{{ $e['label'] }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <label class="field-label" for="claim_producer">{{ __('Producătorul') }}</label>
                    <select id="claim_producer" name="producer_id" class="field-input" required :disabled="!ev">
                        <option value="">{{ __('Alege…') }}</option>
                        <template x-for="p in (map[ev] || [])" :key="p.id"><option :value="p.id" x-text="p.name"></option></template>
                    </select>
                </div>
                <button class="btn-primary" :disabled="!ev">{{ __('Scrie recenzia') }}</button>
            </div>
        </form>
    @endif
    <div class="mt-8 grid gap-4 md:grid-cols-2">
        @forelse ($reviews as $review)
            <div class="card card-pad">
                <div class="flex items-center justify-between">
                    <p class="font-medium">{{ $review->subjectLabel() }}@if ($review->event) <span class="text-xs text-ink-soft">· {{ format_date_local($review->event->event_date) }}</span>@endif</p>
                    <x-status :status="$review->status" />
                </div>
                @include('site.partials.stars', ['rating' => $review->rating])
                @if ($review->body)<p class="mt-2 text-sm text-ink-soft">„{{ $review->body }}”</p>@endif
                @if ($review->status->value === 'rejected' && $review->moderation_note)<p class="mt-2 text-xs text-red-700">{{ $review->moderation_note }}</p>@endif
            </div>
        @empty
            <x-empty class="md:col-span-2" :title="__('Nicio recenzie încă')" :text="__('După ce cumperi de la un producător la târg, vei putea lăsa o recenzie.')" />
        @endforelse
    </div>
</x-layouts.app>
