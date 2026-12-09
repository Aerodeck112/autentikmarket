<?php

namespace App\Services\WhatsApp;

use App\Support\Settings;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Client minimal pentru Meta WhatsApp Cloud API (graph.facebook.com).
 * Datele de acces se introduc în CRM → WhatsApp → Setări; token-ul și App Secret sunt păstrate criptate (APP_KEY).
 */
class WhatsAppClient
{
    public const BASE = 'https://graph.facebook.com';

    public static function secret(string $key): string
    {
        $stored = (string) Settings::get("whatsapp.{$key}", '');
        try {
            return $stored === '' ? '' : Crypt::decryptString($stored);
        } catch (Throwable) {
            return '';
        }
    }

    public static function configured(): bool
    {
        return trim((string) Settings::get('whatsapp.phone_number_id', '')) !== '' && self::secret('token') !== '';
    }

    public static function version(): string
    {
        $v = trim((string) Settings::get('whatsapp.api_version', 'v23.0'));

        return preg_match('/^v\d{2,3}\.\d$/', $v) ? $v : 'v23.0';
    }

    protected function http(): PendingRequest
    {
        return Http::withToken(self::secret('token'))->acceptJson()->timeout(20)->baseUrl(self::BASE.'/'.self::version());
    }

    /**
     * Mesaj din șablon aprobat. Marketingul poate merge prin Marketing Messages API (recomandat de Meta;
     * pe Cloud API marketingul se oprește în 2027) — bifa din Setări.
     *
     * @param  list<string>  $params  valorile pentru {{1}}, {{2}}… din corpul șablonului
     * @return string wamid (id-ul mesajului la Meta)
     */
    public function sendTemplate(string $to, string $template, string $language, array $params = [], bool $marketing = true): string
    {
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'template',
            'template' => array_filter([
                'name' => $template,
                'language' => ['code' => $language],
                'components' => $params ? [[
                    'type' => 'body',
                    'parameters' => array_map(fn ($p) => ['type' => 'text', 'text' => (string) $p], array_values($params)),
                ]] : null,
            ]),
        ];
        $endpoint = $marketing && Settings::get('whatsapp.use_mm_api', '0') === '1' ? 'marketing_messages' : 'messages';

        return $this->messageId($this->http()->post($this->phoneId().'/'.$endpoint, $payload));
    }

    /** Text liber — permis doar în 24 de ore de la ultimul mesaj primit de la client (răspuns). */
    public function sendText(string $to, string $text): string
    {
        return $this->messageId($this->http()->post($this->phoneId().'/messages', [
            'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to,
            'type' => 'text', 'text' => ['preview_url' => true, 'body' => $text],
        ]));
    }

    /** @return list<array<string, mixed>> șabloanele contului WhatsApp Business (toate paginile) */
    public function templates(): array
    {
        $waba = trim((string) Settings::get('whatsapp.waba_id', ''));
        if ($waba === '') {
            throw new RuntimeException(__('Completează „WhatsApp Business Account ID” în setări.'));
        }
        $out = [];
        $query = ['fields' => 'name,language,status,category,components', 'limit' => 100];
        for ($page = 0; $page < 20; $page++) {
            $res = $this->http()->get($waba.'/message_templates', $query);
            $this->guard($res);
            $out = array_merge($out, $res->json('data') ?? []);
            $after = $res->json('paging.cursors.after');
            if (! $res->json('paging.next') || ! $after) {
                break;
            }
            $query['after'] = $after;
        }

        return $out;
    }

    /** @return array<string, mixed> numărul afișat, numele verificat, calitatea — pentru „Testează conexiunea” */
    public function phoneInfo(): array
    {
        $res = $this->http()->get($this->phoneId(), ['fields' => 'display_phone_number,verified_name,quality_rating']);
        $this->guard($res);

        return $res->json();
    }

    protected function phoneId(): string
    {
        $id = trim((string) Settings::get('whatsapp.phone_number_id', ''));
        if ($id === '' || ! self::configured()) {
            throw new RuntimeException(__('WhatsApp nu este configurat (CRM → WhatsApp → Setări).'));
        }

        return $id;
    }

    protected function messageId(Response $res): string
    {
        $this->guard($res);
        $id = $res->json('messages.0.id');
        if (! $id) {
            throw new RuntimeException(__('Răspuns neașteptat de la WhatsApp.'));
        }

        return (string) $id;
    }

    protected function guard(Response $res): void
    {
        if ($res->failed()) {
            throw new WhatsAppException(
                (string) ($res->json('error.error_data.details') ?: $res->json('error.message') ?: 'HTTP '.$res->status()),
                (string) ($res->json('error.code') ?? $res->status())
            );
        }
    }
}
