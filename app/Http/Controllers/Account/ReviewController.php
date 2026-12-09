<?php

namespace App\Http\Controllers\Account;

use App\Enums\RegistrationStatus;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Producer;
use App\Models\ProducerCustomerInteraction;
use App\Models\Review;
use App\Models\User;
use App\Services\Checkin\InteractionService;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Recenzii: doar pentru interacțiuni reale client → producător → eveniment. Intră în moderare.
 */
class ReviewController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();

        return view('account.reviews', [
            'reviews' => $user->reviews()->with(['producer', 'event'])->latest('id')->get(),
            'pending' => self::pendingFor($user)->with(['producer', 'event'])->latest('id')->limit(100)->get(),
            'claimable' => $this->claimable($user),
            'events' => EventReviewController::reviewable($user),
        ]);
    }

    /** Cumpărăturile clientului fără recenzie (pentru ediția respectivă). */
    public static function pendingFor(User $user): HasMany
    {
        return $user->interactions()
            ->whereDoesntHave('producer.reviews', fn ($q) => $q->where('user_id', $user->id)->whereColumn('reviews.event_id', 'producer_customer_interactions.event_id'));
    }

    /**
     * Edițiile la care clientul a fost (check-in) și producătorii prezenți acolo de la care nu are încă
     * o cumpărătură înregistrată — pentru „Am cumpărat și de la…”.
     *
     * @return array<int, array{label: string, producers: array<int, string>}>
     */
    protected function claimable(User $user): array
    {
        $bought = $user->interactions()->get(['event_id', 'producer_id'])->groupBy('event_id')->map(fn ($g) => $g->pluck('producer_id')->all());
        $out = [];
        $events = Event::whereIn('id', $user->checkins()->select('event_id'))->whereNotIn('status', ['draft', 'cancelled'])
            ->whereDate('event_date', '<=', today())->orderByDesc('event_date')->limit(24)->get();
        foreach ($events as $event) {
            $producers = Producer::whereHas('registrations', fn ($r) => $r->where('event_id', $event->id)->where('status', RegistrationStatus::Approved->value))
                ->whereNotIn('id', $bought->get($event->id, []))
                ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $user->id))
                ->orderBy('brand_name')->pluck('brand_name', 'id')->all();
            if ($producers) {
                $out[$event->id] = ['label' => $event->shortLabel(), 'producers' => $producers];
            }
        }

        return $out;
    }

    /** „Am cumpărat și de la…”: cumpărătura se înregistrează (sursa customer_claim) și clientul trece la recenzie. */
    public function claim(Request $request, InteractionService $interactions): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'event_id' => ['required', 'integer'],
            'producer_id' => ['required', 'integer'],
        ]);
        $claimable = $this->claimable($user);
        abort_unless(isset($claimable[$data['event_id']]['producers'][$data['producer_id']]), 422, __('Poți alege doar producători prezenți la o ediție la care ai fost.'));

        $interaction = $interactions->record(Event::findOrFail($data['event_id']), Producer::findOrFail($data['producer_id']), $user, 'customer_claim');

        return redirect()->to(URL::temporarySignedRoute('reviews.create', now()->addDays(7), ['interaction' => $interaction->id]));
    }

    public function create(Request $request, ProducerCustomerInteraction $interaction): View|RedirectResponse
    {
        abort_unless($interaction->user_id === $request->user()->id, 403);
        $existing = Review::where(['user_id' => $interaction->user_id, 'producer_id' => $interaction->producer_id, 'event_id' => $interaction->event_id])->first();
        if ($existing) {
            return redirect()->route('account.reviews')->with('info', __('Ai lăsat deja o recenzie pentru acest producător la acest târg.'));
        }

        return view('account.review-form', ['interaction' => $interaction->load(['producer', 'event'])]);
    }

    public function store(Request $request, ProducerCustomerInteraction $interaction): RedirectResponse
    {
        abort_unless($interaction->user_id === $request->user()->id, 403);
        $data = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'body' => ['nullable', 'string', 'max:2000'],
            'product_name' => ['nullable', 'string', 'max:150'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.config('autentik.uploads.image_max_kb')],
        ]);

        $exists = Review::where(['user_id' => $interaction->user_id, 'producer_id' => $interaction->producer_id, 'event_id' => $interaction->event_id])->exists();
        if ($exists) {
            return redirect()->route('account.reviews')->with('info', __('Ai lăsat deja o recenzie pentru acest producător la acest târg.'));
        }

        $photo = $request->hasFile('photo')
            ? $request->file('photo')->storeAs('reviews/'.now()->format('Y/m'), Str::uuid().'.'.$request->file('photo')->extension(), 'public')
            : null;

        Review::create([
            'user_id' => $interaction->user_id,
            'producer_id' => $interaction->producer_id,
            'event_id' => $interaction->event_id,
            'interaction_id' => $interaction->id,
            'rating' => $data['rating'],
            'body' => $data['body'] ?? null,
            'product_name' => $data['product_name'] ?? null,
            'photo_path' => $photo,
            'language' => $request->user()->preferredLanguage()->value,
        ]);

        return redirect()->route('account.reviews')->with('success', __('Mulțumim! Recenzia ta a intrat în moderare.'));
    }
}
