<x-layouts.app :title="__('Părerea ta despre târg')" :area="$as === 'producer' ? 'producer' : 'account'">
    <div class="mx-auto max-w-xl">
        <p class="eyebrow">{{ $event->editionLabel() ?? $event->t('title') }} · {{ format_date_local($event->event_date) }} · {{ $event->localizedCity() }}</p>
        <h1 class="mt-2 text-3xl">{{ $as === 'producer' ? __('Cum a fost târgul pentru tine, ca producător?') : __('Cum ți s-a părut târgul?') }}</h1>
        <form method="POST" action="{{ route('account.reviews.event.store', $event) }}" enctype="multipart/form-data" class="card card-pad mt-6 space-y-5" x-data="{ rating: {{ (int) old('rating', 5) }} }">
            @csrf
            <div>
                <p class="field-label">{{ __('Nota ta') }} *</p>
                <div class="flex gap-1 text-4xl">
                    @for ($i = 1; $i <= 5; $i++)
                        <button type="button" @click="rating = {{ $i }}" :class="rating >= {{ $i }} ? 'text-honey' : 'text-line'" aria-label="{{ $i }}">★</button>
                    @endfor
                </div>
                <input type="hidden" name="rating" :value="rating">
            </div>
            <x-textarea name="body" :label="$as === 'producer' ? __('Cum a fost organizarea, publicul, vânzările? (opțional)') : __('Ce ți-a plăcut, ce am putea face mai bine? (opțional)')" rows="5" />
            <x-input name="photo" type="file" :label="__('Fotografie de la târg (opțional)')" accept="image/jpeg,image/png,image/webp" />
            <p class="text-xs text-ink-soft">{{ $as === 'producer' ? __('După moderare, părerea ta poate apărea pe site, cu numele brandului tău.') : __('După moderare, părerea ta poate apărea pe site, cu prenumele și inițiala numelui.') }}</p>
            <button class="btn-primary btn-lg w-full">{{ __('Trimite părerea') }}</button>
        </form>
    </div>
</x-layouts.app>
