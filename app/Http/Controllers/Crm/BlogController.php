<?php

namespace App\Http\Controllers\Crm;

use App\Enums\BlogStatus;
use App\Http\Controllers\Controller;
use App\Models\BlogPost;
use App\Models\Event;
use App\Models\Media;
use App\Services\AuditLogger;
use App\Services\Blog\BlogDraftGenerator;
use App\Support\RichText;
use App\Support\Uploads;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Blog: DRAFT → REVIEW → PUBLISHED. Nimic generat automat nu se publică singur. */
class BlogController extends Controller
{
    public function index(Request $request): View
    {
        return view('crm.blog.index', [
            'posts' => BlogPost::with(['event', 'author'])->withCount('photos')
                ->when($request->input('status'), fn ($q, $s) => $q->where('status', $s))
                ->when(trim((string) $request->input('q')), fn ($q, $t) => $q->where(fn ($w) => $w->where('title_ro', 'like', "%{$t}%")->orWhere('title_hu', 'like', "%{$t}%")->orWhere('tags', 'like', "%{$t}%")))
                ->latest('id')->paginate(25)->withQueryString(),
            'events' => Event::where('status', 'completed')->doesntHave('blogPosts')->orderByDesc('event_date')->limit(10)->get(),
        ]);
    }

    public function create(): View
    {
        return view('crm.blog.form', ['post' => new BlogPost, 'events' => Event::orderByDesc('event_date')->limit(30)->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $post = new BlogPost;
        $this->applyPublishDate($post, $data);
        $post->fill($data);
        $post->author_id = $request->user()->id;
        $post->save();

        return redirect()->route('crm.blog.edit', $post)->with('success', __('Articolul a fost salvat ca ciornă.'));
    }

    public function edit(BlogPost $post): View
    {
        return view('crm.blog.form', ['post' => $post->load('photos'), 'events' => Event::orderByDesc('event_date')->limit(30)->get()]);
    }

    /** Previzualizare exact ca pe site (și pentru ciorne), în limba aleasă. */
    public function preview(Request $request, BlogPost $post): View
    {
        app()->setLocale($request->input('lang') === 'hu' ? 'hu' : 'ro');
        $post->load(['event.photos', 'photos', 'author']);

        return view('site.blog.show', ['post' => $post, 'related' => collect(), 'previewing' => true]);
    }

    public function duplicate(Request $request, BlogPost $post): RedirectResponse
    {
        $copy = $post->replicate(['slug_ro', 'slug_hu', 'cover_path', 'is_featured', 'generated_by']);
        $copy->title_ro = $post->title_ro.' (copie)';
        $copy->title_hu = $post->title_hu.' (másolat)';
        $copy->author_id = $request->user()->id;
        $copy->generated_by = 'manual';
        $copy->save();

        return redirect()->route('crm.blog.edit', $copy)->with('success', __('Am creat o copie (ciornă). Imaginile se adaugă din nou, dacă e nevoie.'));
    }

    public function destroy(BlogPost $post): RedirectResponse
    {
        foreach ($post->photos as $photo) {
            Storage::disk($photo->disk)->delete(array_filter([$photo->path, $photo->thumb_path]));
            $photo->delete();
        }
        if ($post->cover_path) {
            Storage::disk('public')->delete($post->cover_path);
        }
        AuditLogger::log('blog.deleted', $post, ['title' => $post->title_ro], []);
        $post->delete();
        Cache::forget('sitemap.xml');

        return redirect()->route('crm.blog.index')->with('success', __('Articolul a fost șters.'));
    }

    /** Imagine inserată în text din editor: răspunde cu adresa ei. */
    public function uploadImage(Request $request): JsonResponse
    {
        $request->validate(['image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:'.config('autentik.uploads.image_max_kb')]]);
        $path = Uploads::storeImage($request->file('image'), 'blog/'.now()->format('Y/m'));

        return response()->json(['url' => Storage::disk('public')->url($path)]);
    }

    /** Galerie: mai multe fotografii deodată, afișate la finalul articolului. */
    public function uploadPhotos(Request $request, BlogPost $post): RedirectResponse
    {
        $request->validate([
            'photos' => ['required', 'array', 'max:30'],
            'photos.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:'.config('autentik.uploads.image_max_kb')],
        ]);
        $order = (int) $post->photos()->max('sort_order');
        foreach ($request->file('photos') as $file) {
            $path = Uploads::storeImage($file, "blog/{$post->id}/gallery");
            $size = @getimagesize(Storage::disk('public')->path($path)) ?: [null, null];
            $post->photos()->create([
                'collection' => 'blog_gallery', 'disk' => 'public', 'path' => $path, 'mime' => $file->getMimeType(), 'size' => $file->getSize(),
                'width' => $size[0], 'height' => $size[1], 'uploaded_by' => $request->user()->id, 'sort_order' => ++$order,
            ]);
        }

        return back()->with('success', __('Fotografiile au fost adăugate în galerie.'));
    }

    public function updatePhoto(Request $request, BlogPost $post, Media $media): RedirectResponse
    {
        abort_unless($media->mediable_type === $post->getMorphClass() && (int) $media->mediable_id === $post->id, 404);
        $media->update($request->validate(['caption_ro' => ['nullable', 'string', 'max:255'], 'caption_hu' => ['nullable', 'string', 'max:255']]));

        return back()->with('success', __('Descrierea fotografiei a fost salvată.'));
    }

    public function deletePhoto(BlogPost $post, Media $media): RedirectResponse
    {
        abort_unless($media->mediable_type === $post->getMorphClass() && (int) $media->mediable_id === $post->id, 404);
        Storage::disk($media->disk)->delete(array_filter([$media->path, $media->thumb_path]));
        $media->delete();

        return back()->with('success', __('Fotografia a fost ștearsă.'));
    }

    public function update(Request $request, BlogPost $post): RedirectResponse
    {
        $data = $this->validated($request, $post);
        $this->applyPublishDate($post, $data);
        $post->update($data);
        Cache::forget('sitemap.xml');

        return back()->with('success', __('Articolul a fost salvat.'));
    }

    public function status(Request $request, BlogPost $post): RedirectResponse
    {
        $request->validate(['status' => ['required', Rule::enum(BlogStatus::class)]]);
        $to = BlogStatus::from($request->input('status'));
        $old = $post->status;
        $post->forceFill([
            'status' => $to,
            'published_at' => $to === BlogStatus::Published ? ($post->published_at ?? now()) : $post->published_at,
        ])->save();
        AuditLogger::log('blog.status_changed', $post, ['status' => $old], ['status' => $to]);
        Cache::forget('sitemap.xml');

        return back()->with('success', __('Statusul articolului: :s', ['s' => $to->label()]));
    }

    /** Data publicării (în viitor = articol programat: apare singur pe site la data aleasă, dacă e „Publicat”). */
    protected function applyPublishDate(BlogPost $post, array &$data): void
    {
        if (array_key_exists('publish_at', $data)) {
            if ($data['publish_at']) {
                $post->forceFill(['published_at' => Carbon::parse($data['publish_at'])]);
            }
            unset($data['publish_at']);
        }
    }

    public function fromEvent(Event $event, BlogDraftGenerator $generator): RedirectResponse
    {
        $post = $generator->generate($event);

        return redirect()->route('crm.blog.edit', $post)->with('success', __('Draft generat din datele evenimentului. Revizuiește-l înainte de publicare.'));
    }

    protected function validated(Request $request, ?BlogPost $post = null): array
    {
        $data = $request->validate([
            'title_ro' => ['required', 'string', 'max:255'],
            'title_hu' => ['required', 'string', 'max:255'],
            'slug_ro' => ['nullable', 'string', 'max:190', 'alpha_dash', Rule::unique('blog_posts', 'slug_ro')->ignore($post?->id)],
            'slug_hu' => ['nullable', 'string', 'max:190', 'alpha_dash', Rule::unique('blog_posts', 'slug_hu')->ignore($post?->id)],
            'excerpt_ro' => ['nullable', 'string', 'max:1000'],
            'excerpt_hu' => ['nullable', 'string', 'max:1000'],
            'body_ro' => ['nullable', 'string', 'max:100000'],
            'body_hu' => ['nullable', 'string', 'max:100000'],
            'meta_title_ro' => ['nullable', 'string', 'max:255'],
            'meta_title_hu' => ['nullable', 'string', 'max:255'],
            'meta_description_ro' => ['nullable', 'string', 'max:255'],
            'meta_description_hu' => ['nullable', 'string', 'max:255'],
            'event_id' => ['nullable', 'exists:events,id'],
            'cover' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.config('autentik.uploads.image_max_kb')],
            'remove_cover' => ['nullable', 'boolean'],
            'tags' => ['nullable', 'string', 'max:255'],
            'is_featured' => ['nullable', 'boolean'],
            'publish_at' => ['nullable', 'date'],
        ]);
        foreach (['body_ro', 'body_hu'] as $b) {
            $data[$b] = RichText::sanitize($data[$b] ?? null);
        }
        $data['tags'] = collect(explode(',', (string) ($data['tags'] ?? '')))->map(fn ($t) => trim(mb_strtolower($t)))->filter()->unique()->take(10)->implode(', ') ?: null;
        $data['is_featured'] = $request->boolean('is_featured');
        if ($request->boolean('remove_cover') && $post?->cover_path) {
            Storage::disk('public')->delete($post->cover_path);
            $data['cover_path'] = null;
        }
        unset($data['remove_cover']);
        if ($request->hasFile('cover')) {
            if ($post?->cover_path) {
                Storage::disk('public')->delete($post->cover_path);
            }
            $data['cover_path'] = Uploads::storeImage($request->file('cover'), 'blog');
        }
        unset($data['cover']);
        foreach (['slug_ro', 'slug_hu'] as $s) {
            if (blank($data[$s] ?? null)) {
                unset($data[$s]);
            }
        }

        return $data;
    }
}
