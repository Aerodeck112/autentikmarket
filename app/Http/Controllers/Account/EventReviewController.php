<?php

namespace App\Http\Controllers\Account;

use App\Enums\RegistrationStatus;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Review;
use App\Models\User;
use App\Support\Uploads;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Recenzii despre TÂRG: le scriu vizitatorii care au fost (check-in) și producătorii care au participat
 * cu stand. Una pe ediție; intră în moderare, ca recenziile pentru producători.
 */
class EventReviewController extends Controller
{
    /** Edițiile încheiate (sau de azi) la care contul a fost și pe care încă nu le-a evaluat. */
    public static function reviewable(User $user, int $limit = 6): Collection
    {
        $producerId = $user->producer?->id;

        return Event::query()
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->whereDate('event_date', '<=', today())
            ->where(fn ($q) => $q->whereIn('id', $user->checkins()->select('event_id'))
                ->when($producerId, fn ($w) => $w->orWhereHas('registrations', fn ($r) => $r->where('producer_id', $producerId)->where('status', RegistrationStatus::Approved->value))))
            ->whereDoesntHave('reviews', fn ($r) => $r->where('user_id', $user->id)->whereNull('producer_id'))
            ->orderByDesc('event_date')->limit($limit)->get();
    }

    public function create(Request $request, Event $event): View|RedirectResponse
    {
        [$ok, $as] = $this->eligibility($request->user(), $event);
        if (! $ok) {
            return redirect()->route('account.reviews')->with('error', __('Poți evalua doar un târg la care ai fost (sau la care ai avut stand) și care a avut deja loc.'));
        }
        if ($this->existing($request->user(), $event)) {
            return redirect()->route('account.reviews')->with('info', __('Ai evaluat deja acest târg. Mulțumim!'));
        }

        return view('account.event-review-form', ['event' => $event, 'as' => $as]);
    }

    public function store(Request $request, Event $event): RedirectResponse
    {
        $user = $request->user();
        [$ok, $as] = $this->eligibility($user, $event);
        abort_unless($ok, 403);
        $data = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'body' => ['nullable', 'string', 'max:2000'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.config('autentik.uploads.image_max_kb')],
        ]);
        if ($this->existing($user, $event)) {
            return redirect()->route('account.reviews')->with('info', __('Ai evaluat deja acest târg. Mulțumim!'));
        }

        Review::create([
            'user_id' => $user->id,
            'author_type' => $as,
            'producer_id' => null,
            'event_id' => $event->id,
            'rating' => $data['rating'],
            'body' => $data['body'] ?? null,
            'photo_path' => $request->hasFile('photo') ? Uploads::storeImage($request->file('photo'), 'reviews/'.now()->format('Y/m')) : null,
            'language' => $user->preferredLanguage()->value,
        ]);

        $back = $as === 'producer' ? route('producer.dashboard') : route('account.reviews');

        return redirect()->to($back)->with('success', __('Mulțumim! Părerea ta despre târg a intrat în moderare.'));
    }

    /** @return array{0: bool, 1: string} poate evalua?, în calitate de visitor | producer */
    protected function eligibility(User $user, Event $event): array
    {
        if (in_array($event->status->value, ['draft', 'cancelled'], true) || $event->event_date->isAfter(today())) {
            return [false, 'visitor'];
        }
        $producer = $user->producer;
        if ($producer && $event->registrations()->where('producer_id', $producer->id)->where('status', RegistrationStatus::Approved->value)->exists()) {
            return [true, 'producer'];
        }

        return [$user->checkins()->where('event_id', $event->id)->exists(), 'visitor'];
    }

    protected function existing(User $user, Event $event): bool
    {
        return Review::where('user_id', $user->id)->where('event_id', $event->id)->whereNull('producer_id')->exists();
    }
}
