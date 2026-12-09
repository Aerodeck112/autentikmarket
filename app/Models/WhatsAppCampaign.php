<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WhatsAppCampaign extends Model
{
    protected $table = 'whatsapp_campaigns';

    protected $guarded = ['id', 'status', 'recipients_count', 'sent_count', 'delivered_count', 'read_count', 'failed_count', 'started_at', 'finished_at'];

    protected $casts = [
        'params' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function messages(): HasMany
    {
        return $this->hasMany(WhatsAppMessage::class, 'whatsapp_campaign_id');
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'draft' => __('Ciornă'),
            'sending' => __('Se trimite'),
            'paused' => __('Oprită temporar'),
            'sent' => __('Trimisă'),
            'cancelled' => __('Anulată'),
            default => $this->status,
        };
    }
}
