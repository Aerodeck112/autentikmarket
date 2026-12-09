<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Șablon de mesaj aprobat în Meta (sincronizat din contul WhatsApp Business). */
class WhatsAppTemplate extends Model
{
    protected $table = 'whatsapp_templates';

    protected $guarded = ['id'];

    protected $casts = ['synced_at' => 'datetime'];

    /** „ro”, „hu”, „en_US” → codul scurt de limbă, pentru alegerea variantei potrivite destinatarului. */
    public function shortLanguage(): string
    {
        return strtolower(substr($this->language, 0, 2));
    }
}
