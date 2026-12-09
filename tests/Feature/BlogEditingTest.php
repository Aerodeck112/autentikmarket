<?php

namespace Tests\Feature;

use App\Enums\BlogStatus;
use App\Models\BlogPost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Blog editabil din CRM: editor vizual (HTML curățat), imagini, galerie, etichete, programare, evidențiat, previzualizare. */
class BlogEditingTest extends TestCase
{
    use RefreshDatabase;

    protected function form(array $over = []): array
    {
        return array_merge([
            'title_ro' => 'Rețeta de cozonac', 'title_hu' => 'Kalácsrecept',
            'body_ro' => '<h2>Ingrediente</h2><ul><li><p>făină</p></li></ul><p style="text-align: center">Bun <strong>poftă</strong>!</p><script>alert(1)</script><a href="javascript:alert(1)">x</a><img src="/storage/blog/a.jpg" onerror="alert(2)"><div data-youtube-video=""><iframe src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ"></iframe></div><iframe src="https://evil.example/x"></iframe>',
            'body_hu' => '<p>Jó étvágyat!</p>',
            'tags' => 'Rețete, Producători, rețete', 'is_featured' => '1',
        ], $over);
    }

    public function test_rich_content_is_sanitized_and_rendered(): void
    {
        $this->actingAs($this->admin('organizer'))->post(route('crm.blog.store'), $this->form())->assertRedirect();
        $post = BlogPost::firstOrFail();

        $this->assertStringContainsString('<h2>Ingrediente</h2>', $post->body_ro);
        $this->assertStringContainsString('style="text-align: center"', $post->body_ro);
        $this->assertStringContainsString('youtube-nocookie.com/embed/dQw4w9WgXcQ', $post->body_ro);
        foreach (['<script', 'javascript:', 'onerror', 'evil.example'] as $bad) {
            $this->assertStringNotContainsString($bad, $post->body_ro);
        }
        $this->assertSame('rețete, producători', $post->tags);
        $this->assertTrue($post->is_featured);

        // previzualizare ca pe site, chiar ca ciornă
        $this->get(route('crm.blog.preview', [$post, 'lang' => 'ro']))->assertOk()->assertSee('Previzualizare')->assertSee('<h2>Ingrediente</h2>', false);

        $this->post(route('crm.blog.status', $post), ['status' => 'published']);
        auth()->logout();
        $this->get(lroute('blog.show', $post->slug_ro, 'ro'))->assertOk()->assertSee('<strong>poftă</strong>', false)->assertSee('#rețete');
        $this->get(lroute('blog.index', ['tag' => 'rețete'], 'ro'))->assertSee('Rețeta de cozonac');
        $this->get(lroute('blog.index', ['tag' => 'altceva'], 'ro'))->assertDontSee('Rețeta de cozonac');
        $this->get(lroute('home', [], 'ro'))->assertSee('Rețeta de cozonac')->assertSee('Din blog');
    }

    public function test_old_plain_text_posts_still_render_as_paragraphs(): void
    {
        $post = BlogPost::create(['title_ro' => 'Vechi', 'title_hu' => 'Régi', 'body_ro' => "Primul paragraf.\n\nAl doilea <b>nu e HTML</b>.", 'body_hu' => 'x']);
        $post->forceFill(['status' => BlogStatus::Published, 'published_at' => now()->subDay()])->save();

        $this->get(lroute('blog.show', $post->slug_ro, 'ro'))->assertOk()
            ->assertSee('<p>Primul paragraf.</p>', false)->assertSee('&lt;b&gt;nu e HTML&lt;/b&gt;', false);
    }

    public function test_scheduled_post_appears_only_after_its_date(): void
    {
        $this->actingAs($this->admin())->post(route('crm.blog.store'), $this->form(['publish_at' => now()->addDays(2)->format('Y-m-d\TH:i')]));
        $post = BlogPost::firstOrFail();
        $this->post(route('crm.blog.status', $post), ['status' => 'published']);
        $this->assertTrue($post->fresh()->published_at->isFuture());
        $this->get(route('crm.blog.index'))->assertSee('programat');

        auth()->logout();
        $this->get(lroute('blog.index', [], 'ro'))->assertDontSee('Rețeta de cozonac');
        $this->travel(3)->days();
        $this->get(lroute('blog.index', [], 'ro'))->assertSee('Rețeta de cozonac');
    }

    public function test_images_gallery_duplicate_and_delete(): void
    {
        Storage::fake('public');
        $this->actingAs($this->admin('organizer'));
        $this->postJson(route('crm.blog.images'), ['image' => UploadedFile::fake()->image('in-text.jpg', 800, 600)])->assertOk()->assertJsonStructure(['url']);
        $this->postJson(route('crm.blog.images'), ['image' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])->assertStatus(422);

        $this->post(route('crm.blog.store'), $this->form(['cover' => UploadedFile::fake()->image('cover.jpg', 1200, 800)]));
        $post = BlogPost::firstOrFail();
        $this->post(route('crm.blog.photos', $post), ['photos' => [UploadedFile::fake()->image('1.jpg', 600, 400), UploadedFile::fake()->image('2.jpg', 600, 400)]])->assertSessionHas('success');
        $this->assertCount(2, $post->photos()->get());
        $photo = $post->photos()->first();
        $this->put(route('crm.blog.photos.update', [$post, $photo]), ['caption_ro' => 'Standul cu miere', 'caption_hu' => 'Mézes stand'])->assertSessionHas('success');
        $this->assertSame('Standul cu miere', $photo->fresh()->caption_ro);
        $this->get(route('crm.blog.edit', $post))->assertOk()->assertSee('Galerie foto');

        $this->post(route('crm.blog.duplicate', $post))->assertRedirect();
        $copy = BlogPost::latest('id')->first();
        $this->assertSame(BlogStatus::Draft, $copy->status);
        $this->assertStringContainsString('(copie)', $copy->title_ro);

        $paths = $post->photos()->pluck('path')->push($post->cover_path);
        $this->delete(route('crm.blog.destroy', $post))->assertRedirect(route('crm.blog.index'));
        $this->assertNull(BlogPost::find($post->id));
        foreach ($paths as $p) {
            Storage::disk('public')->assertMissing($p);
        }
    }
}
