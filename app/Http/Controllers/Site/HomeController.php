<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Models\BlogPost;
use App\Models\Event;
use App\Models\Media;
use App\Models\Producer;
use App\Models\ProducerCategory;
use App\Models\Review;
use Illuminate\View\View;

class HomeController extends Controller
{
    public function index(): View
    {
        // Fără cache de modele Eloquent (Laravel 13 restricționează unserialize pe clase) — interogări indexate, ieftine.
        $data = (function () {
            $upcoming = Event::upcoming()->with('venue')->limit(4)->get();

            return [
                'nextEvent' => $upcoming->first(),
                'upcoming' => $upcoming,
                'producers' => Producer::publicListing()->with('category')
                    ->orderByRaw('case when logo_path is null and cover_path is null then 1 else 0 end')
                    ->latest('approved_at')->limit(8)->get(),
                'producersCount' => Producer::publicListing()->count(),
                'categories' => ProducerCategory::where('active', true)->withCount(['producers' => fn ($q) => $q->publicListing()])->orderBy('sort_order')->get(),
                'posts' => BlogPost::published()->orderByDesc('is_featured')->latest('published_at')->limit(3)->get(),
                'gallery' => Media::where('collection', 'event_photos')->latest('id')->limit(8)->get(),
                // Păreri despre târg (vizitatori și producători) + recenzii ale producătorilor publici.
                'reviews' => Review::approved()->with(['user.producer', 'producer', 'event'])->whereNotNull('body')
                    ->where(fn ($q) => $q->whereNull('producer_id')->orWhereHas('producer', fn ($p) => $p->publicListing()))
                    ->orderByRaw('case when producer_id is null then 0 else 1 end')->latest('moderated_at')->limit(6)->get(),
                'fairRating' => [
                    'avg' => round((float) Review::approved()->aboutEvents()->avg('rating'), 1),
                    'count' => Review::approved()->aboutEvents()->count(),
                ],
            ];
        })();

        return view('site.home', $data);
    }
}
