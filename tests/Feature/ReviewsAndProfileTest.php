<?php

namespace Tests\Feature;

use App\Enums\EventStatus;
use App\Enums\ReviewStatus;
use App\Models\Checkin;
use App\Models\Event;
use App\Models\ProducerCustomerInteraction;
use App\Models\Review;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** Recenzii din contul clientului (producători și târg), recenzii pe prima pagină, descriere + poză în cont. */
class ReviewsAndProfileTest extends TestCase
{
    use RefreshDatabase;

    protected function pastEvent(): Event
    {
        return Event::factory()->create(['status' => EventStatus::Completed->value, 'event_date' => today()->subDays(3)->toDateString()]);
    }

    public function test_buyer_reviews_producers_bought_from_and_can_claim_another_present_producer(): void
    {
        $event = $this->pastEvent();
        $buyer = $this->visitor();
        [$a, $b, $absent] = [$this->approvedProducer(), $this->approvedProducer(), $this->approvedProducer()];
        foreach ([$a, $b] as $p) {
            $event->registrations()->create(['producer_id' => $p->id, 'status' => 'approved']);
        }
        Checkin::create(['event_id' => $event->id, 'user_id' => $buyer->id, 'method' => 'qr', 'checked_in_at' => now()->subDays(3)]);
        $i = ProducerCustomerInteraction::create(['event_id' => $event->id, 'producer_id' => $a->id, 'user_id' => $buyer->id, 'source' => 'customer_scan']);

        $this->actingAs($buyer)->get(route('account.index'))->assertSee('așteaptă recenzia ta');
        $this->get(route('account.history'))->assertSee('Scrie recenzia');
        $page = $this->get(route('account.reviews'))->assertOk()->assertSee($a->brand_name)->assertSee('Ai cumpărat și de la alt producător?')->assertSee($b->brand_name);
        $this->assertStringNotContainsString($absent->brand_name, $page->getContent(), 'doar producătorii prezenți la ediție');

        $this->post(URL::temporarySignedRoute('reviews.store', now()->addHour(), ['interaction' => $i->id]), ['rating' => 5, 'body' => 'Miere excelentă'])->assertRedirect(route('account.reviews'));
        $this->assertSame(ReviewStatus::Pending, Review::where('producer_id', $a->id)->first()->status);

        // „am cumpărat și de la…”: producător prezent → formularul de recenzie
        $this->post(route('account.reviews.claim'), ['event_id' => $event->id, 'producer_id' => $b->id])->assertRedirect();
        $this->assertDatabaseHas('producer_customer_interactions', ['user_id' => $buyer->id, 'producer_id' => $b->id, 'source' => 'customer_claim']);
        // producător absent sau ediție nevizitată → refuzat
        $this->post(route('account.reviews.claim'), ['event_id' => $event->id, 'producer_id' => $absent->id])->assertStatus(422);
        $other = $this->pastEvent();
        $this->post(route('account.reviews.claim'), ['event_id' => $other->id, 'producer_id' => $a->id])->assertStatus(422);
    }

    public function test_buyer_and_producer_review_the_fair_and_it_shows_on_home_and_event_page(): void
    {
        $event = $this->pastEvent();
        $buyer = $this->visitor();
        Checkin::create(['event_id' => $event->id, 'user_id' => $buyer->id, 'method' => 'qr', 'checked_in_at' => now()->subDays(3)]);
        $producer = $this->approvedProducer();
        $event->registrations()->create(['producer_id' => $producer->id, 'status' => 'approved']);

        $this->actingAs($buyer)->get(route('account.reviews'))->assertSee('Cum ți s-a părut târgul?');
        $this->get(route('account.reviews.event', $event))->assertOk();
        $this->post(route('account.reviews.event.store', $event), ['rating' => 5, 'body' => 'Atmosferă minunată, revin luna viitoare!'])->assertRedirect(route('account.reviews'));
        $this->post(route('account.reviews.event.store', $event), ['rating' => 1, 'body' => 'dublură'])->assertSessionHas('info');

        $this->actingAs($producer->user)->get(route('producer.dashboard'))->assertSee('Cum a fost la târg?');
        $this->post(route('account.reviews.event.store', $event), ['rating' => 4, 'body' => 'Organizare bună, mulți vizitatori.'])->assertRedirect(route('producer.dashboard'));

        $reviews = Review::aboutEvents()->get();
        $this->assertCount(2, $reviews);
        $this->assertSame(['visitor', 'producer'], $reviews->sortBy('id')->pluck('author_type')->values()->all());

        // un vizitator care nu a fost la târg nu poate evalua
        $this->actingAs($this->visitor())->post(route('account.reviews.event.store', $event), ['rating' => 5])->assertForbidden();

        // moderare → apare pe prima pagină și pe pagina ediției
        $admin = $this->admin('organizer');
        $this->actingAs($admin)->get(route('crm.reviews.index', ['status' => 'pending']))->assertOk()->assertSee('Târg');
        foreach ($reviews as $r) {
            $this->post(route('crm.reviews.moderate', $r), ['status' => 'approved'])->assertSessionHas('success');
        }
        auth()->logout();
        $this->get(lroute('home', [], 'ro'))->assertOk()->assertSee('Atmosferă minunată')->assertSee('Organizare bună')->assertSee($producer->brand_name)->assertSee('despre târg');
        $this->get(lroute('events.show', $event, 'ro'))->assertSee('Păreri despre această ediție');
        $this->get(lroute('reviews.index', [], 'hu'))->assertOk()->assertSee('Atmosferă minunată');
    }

    public function test_everyone_edits_description_and_photo_and_super_admin_edits_anyone(): void
    {
        Storage::fake('public');
        $buyer = $this->visitor();
        $this->actingAs($buyer)->put(route('account.profile.update'), [
            'first_name' => $buyer->first_name, 'last_name' => $buyer->last_name, 'email' => $buyer->email, 'preferred_language' => 'ro',
            'bio' => 'Îmi plac brânzeturile.', 'avatar' => UploadedFile::fake()->image('eu.jpg', 300, 300),
        ])->assertSessionHasNoErrors();
        $buyer->refresh();
        $this->assertSame('Îmi plac brânzeturile.', $buyer->bio);
        Storage::disk('public')->assertExists($buyer->avatar_path);
        $old = $buyer->avatar_path;

        // super adminul schimbă poza și descrierea oricui
        $this->actingAs($this->admin())->put(route('crm.users.update', $buyer), [
            'first_name' => $buyer->first_name, 'last_name' => $buyer->last_name, 'email' => $buyer->email, 'preferred_language' => 'ro', 'is_active' => '1',
            'bio' => 'Text corectat de echipă', 'avatar' => UploadedFile::fake()->image('nou.png', 200, 200),
        ])->assertSessionHasNoErrors();
        $buyer->refresh();
        $this->assertSame('Text corectat de echipă', $buyer->bio);
        Storage::disk('public')->assertMissing($old);
        $this->get(route('crm.users.edit', $buyer))->assertSee($buyer->avatarUrl(), false);

        // membru al echipei: Contul meu, ștergerea pozei
        $org = $this->admin('organizer');
        $org->update(['avatar_path' => null]);
        $this->actingAs($org)->put(route('crm.me.update'), ['first_name' => 'Ana', 'last_name' => 'Pop', 'email' => $org->email, 'preferred_language' => 'ro', 'avatar' => UploadedFile::fake()->image('a.jpg', 150, 150)])->assertSessionHasNoErrors();
        $this->assertNotNull($org->fresh()->avatar_path);
        $this->put(route('crm.me.update'), ['first_name' => 'Ana', 'last_name' => 'Pop', 'email' => $org->email, 'preferred_language' => 'ro', 'remove_avatar' => '1'])->assertSessionHasNoErrors();
        $this->assertNull($org->fresh()->avatar_path);
    }
}
