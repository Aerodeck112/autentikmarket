<?php

namespace App\Models;

use App\Enums\ReviewStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class Review extends Model
{
    protected $guarded = ['id', 'status', 'moderated_by', 'moderated_at'];

    protected $casts = [
        'status' => ReviewStatus::class,
        'moderated_at' => 'datetime',
        'rating' => 'integer',
    ];

    public function scopeApproved(Builder $q): Builder
    {
        return $q->where('status', ReviewStatus::Approved->value);
    }

    /** Recenzie despre târg (ediție), nu despre un producător. */
    public function scopeAboutEvents(Builder $q): Builder
    {
        return $q->whereNull('producer_id')->whereNotNull('event_id');
    }

    public function isEventReview(): bool
    {
        return $this->producer_id === null;
    }

    public function byProducer(): bool
    {
        return $this->author_type === 'producer';
    }

    /** Despre ce este recenzia: numele producătorului sau „Autentik Market · 12.10.2026”. */
    public function subjectLabel(?string $locale = null): string
    {
        if ($this->producer) {
            return $this->producer->brand_name;
        }

        return 'Autentik Market'.($this->event ? ' · '.$this->event->event_date->format('d.m.Y').($this->event->city ? ', '.$this->event->localizedCity() : '') : '');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function producer(): BelongsTo
    {
        return $this->belongsTo(Producer::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function moderator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moderated_by');
    }

    public function photoUrl(): ?string
    {
        return $this->photo_path ? Storage::disk('public')->url($this->photo_path) : null;
    }

    /** Afișare publică discretă: „Andrei P.”; la un producător, numele brandului. */
    public function authorDisplayName(): string
    {
        $u = $this->user;
        if (! $u || $u->anonymized_at) {
            return __('Vizitator');
        }
        if ($this->byProducer() && $u->producer) {
            return $u->producer->brand_name;
        }

        return trim($u->first_name.' '.mb_substr((string) $u->last_name, 0, 1).'.');
    }
}
