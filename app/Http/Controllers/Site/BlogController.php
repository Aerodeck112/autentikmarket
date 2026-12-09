<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Models\BlogPost;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class BlogController extends Controller
{
    public function index(Request $request): View
    {
        $tag = trim(mb_strtolower((string) $request->input('tag')));

        return view('site.blog.index', [
            'posts' => BlogPost::published()->when($tag, fn ($q) => $q->where('tags', 'like', '%'.$tag.'%'))
                ->orderByDesc('is_featured')->latest('published_at')->paginate(12)->withQueryString(),
            'tags' => BlogPost::published()->whereNotNull('tags')->pluck('tags')
                ->flatMap(fn ($t) => array_map('trim', explode(',', $t)))->filter()->countBy()->sortDesc()->keys()->take(15),
            'tag' => $tag,
        ]);
    }

    public function show(string $slug): View|RedirectResponse
    {
        $locale = app()->getLocale();
        $column = $locale === 'hu' ? 'slug_hu' : 'slug_ro';
        $post = BlogPost::published()->where($column, $slug)->first();

        if (! $post) {
            // Slug din cealaltă limbă → redirect permanent la URL-ul corect.
            $other = BlogPost::published()->where($locale === 'hu' ? 'slug_ro' : 'slug_hu', $slug)->firstOrFail();

            return redirect(lroute('blog.show', $other->slugFor($locale)), 301);
        }

        $post->load(['event.photos', 'photos', 'author']);
        $related = BlogPost::published()->whereKeyNot($post->id)->latest('published_at')->limit(3)->get();

        return view('site.blog.show', compact('post', 'related'));
    }
}
