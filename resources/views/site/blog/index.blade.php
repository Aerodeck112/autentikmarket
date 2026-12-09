<x-layouts.site :title="__('Blog')" :description="__('Povești din târg, producători și comunitate.')">
    <section class="container-site pt-10">
        <p class="eyebrow">{{ __('Jurnal') }}</p>
        <h1 class="mt-3 text-5xl sm:text-6xl">{{ __('Blog') }}</h1>
        @if ($tags->isNotEmpty())
            <div class="mt-6 flex flex-wrap gap-2">
                <a href="{{ lroute('blog.index') }}" @class(['chip', 'chip-active' => ! $tag])>{{ __('Toate') }}</a>
                @foreach ($tags as $t)<a href="{{ lroute('blog.index', ['tag' => $t]) }}" @class(['chip', 'chip-active' => $tag === $t])>#{{ $t }}</a>@endforeach
            </div>
        @endif
        @if ($posts->isEmpty())
            <x-empty class="mt-10" :title="__('În curând')" :text="__('Primele povești din târg vor apărea aici.')" />
        @else
            <div class="mt-10 grid gap-8 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($posts as $post)
                    <a href="{{ lroute('blog.show', $post->slugFor()) }}" @class(['group', 'sm:col-span-2 lg:col-span-3 lg:grid lg:grid-cols-2 lg:items-center lg:gap-10' => $loop->first && $post->is_featured && $posts->onFirstPage() && ! $tag])>
                        <div class="aspect-[4/3] overflow-hidden rounded-[var(--radius-card)] bg-sand">
                            @if ($post->coverUrl())<img src="{{ $post->coverUrl() }}" alt="" loading="lazy" class="size-full object-cover transition duration-500 group-hover:scale-105">@endif
                        </div>
                        <div>
                        <p class="mt-4 text-xs uppercase tracking-wider text-ink-soft">@if ($post->is_featured)<span class="text-honey">★</span> @endif{{ format_date_local($post->published_at) }} · {{ trans_choice(':n minut de citit|:n minute de citit', $post->readingMinutes(), ['n' => $post->readingMinutes()]) }}</p>
                        <h2 class="mt-1 text-2xl leading-snug group-hover:text-clay">{{ $post->t('title') }}</h2>
                        @if ($post->t('excerpt'))<p class="mt-2 text-sm text-ink-soft">{{ Str::limit($post->t('excerpt'), 140) }}</p>@endif
                        </div>
                    </a>
                @endforeach
            </div>
            {{ $posts->links() }}
        @endif
    </section>
</x-layouts.site>
