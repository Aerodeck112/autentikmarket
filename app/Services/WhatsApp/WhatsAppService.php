<?php

namespace App\Services\WhatsApp;

use App\Enums\ConsentType;
use App\Enums\ProducerStatus;
use App\Enums\RegistrationStatus;
use App\Models\Consent;
use App\Models\Producer;
use App\Models\User;
use App\Models\WhatsAppCampaign;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\AuditLogger;
use App\Support\Phone;
use App\Support\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Marketing pe WhatsApp, prin Meta WhatsApp Cloud API.
 *
 * - Mesajele de marketing pleacă DOAR din șabloane aprobate de Meta și DOAR către cei care au acceptat
 *   mesaje WhatsApp (cumpărători: acord în cont / la înscriere / în CRM; producători: bifa din fișă).
 * - „Are WhatsApp?” se află la trimitere: Meta răspunde cu eroarea 131026 pentru numerele fără WhatsApp;
 *   acestea sunt marcate și excluse din campaniile următoare.
 * - Cine răspunde „STOP” (sau oprește marketingul din WhatsApp) este scos automat din listă.
 */
class WhatsAppService
{
    public const AUDIENCES = [
        'buyers' => false,
        'edition_buyers' => true,
        'producers' => false,
        'edition_producers' => true,
        'team' => false,
    ];

    /** Răspunsuri care opresc mesajele (RO / HU / EN). */
    public const STOP_WORDS = ['stop', 'dezabonare', 'dezabonez', 'nu mai vreau', 'leiratkozás', 'leiratkozom', 'unsubscribe'];

    /** Erori trecătoare: mesajul rămâne în coadă și se reîncearcă (de cel mult 3 ori). */
    public const TRANSIENT = ['130429', '131000', '131056', '131016', '0'];

    public function __construct(protected WhatsAppClient $client) {}

    /** @return array<string, string> */
    public static function audienceLabels(): array
    {
        return [
            'buyers' => __('Cumpărătorii cu acord WhatsApp'),
            'edition_buyers' => __('Cumpărătorii unei ediții (cu acord WhatsApp)'),
            'producers' => __('Producătorii aprobați care acceptă WhatsApp'),
            'edition_producers' => __('Producătorii unei ediții (care acceptă WhatsApp)'),
            'team' => __('Echipa (pentru verificare)'),
        ];
    }

    public static function needsEvent(string $audience): bool
    {
        return self::AUDIENCES[$audience] ?? false;
    }

    /**
     * @return Collection<string, array{phone: string, name: string, language: string, user_id: ?int, producer_id: ?int}>
     */
    public function resolve(string $audience, ?int $eventId = null): Collection
    {
        $out = collect();
        $add = function (?string $phone, string $name, string $lang, ?int $userId, ?int $producerId) use ($out) {
            $key = Phone::key($phone);
            if (! $key || $out->has($key)) {
                return;
            }
            $out->put($key, ['phone' => $key, 'name' => $name, 'language' => $lang === 'hu' ? 'hu' : 'ro', 'user_id' => $userId, 'producer_id' => $producerId]);
        };
        $users = fn () => User::query()->whereNull('anonymized_at')->where('is_active', true)->whereNotNull('phone_key')
            ->where(fn ($q) => $q->whereNull('whatsapp_status')->orWhere('whatsapp_status', '!=', 'invalid'));

        switch ($audience) {
            case 'buyers':
            case 'edition_buyers':
                $q = $users()->where('whatsapp_consent', true)
                    ->when($audience === 'edition_buyers', fn ($x) => $x->whereHas('checkins', fn ($c) => $c->where('event_id', $eventId)));
                foreach ($q->orderBy('id')->cursor() as $u) {
                    $add($u->phone, (string) $u->first_name, $u->preferredLanguage()->value, $u->id, null);
                }
                break;
            case 'producers':
            case 'edition_producers':
                $q = Producer::query()->with('user')->where('whatsapp_opt_in', true)
                    ->when($audience === 'producers', fn ($x) => $x->where('status', ProducerStatus::Approved->value))
                    ->when($audience === 'edition_producers', fn ($x) => $x->whereHas('registrations', fn ($r) => $r->where('event_id', $eventId)->where('status', RegistrationStatus::Approved->value)));
                foreach ($q->orderBy('id')->cursor() as $p) {
                    if ($p->user?->whatsapp_status === 'invalid' && Phone::key($p->user->phone) === Phone::key($p->phone ?: $p->user->phone)) {
                        continue;
                    }
                    $add($p->phone ?: $p->user?->phone, (string) ($p->representative_name ?: $p->brand_name), $p->preferredLanguage()->value, $p->user_id, $p->id);
                }
                break;
            case 'team':
                foreach ($users()->whereHas('roles', fn ($r) => $r->whereIn('name', ['staff', 'organizer', 'admin', 'super_admin']))->cursor() as $u) {
                    $add($u->phone, (string) $u->first_name, $u->preferredLanguage()->value, $u->id, null);
                }
                break;
        }

        return $out;
    }

    // ---- Șabloane --------------------------------------------------------------------------------

    /** Sincronizează șabloanele din contul WhatsApp Business. @return int câte șabloane */
    public function syncTemplates(): int
    {
        $rows = $this->client->templates();
        $seen = [];
        DB::transaction(function () use ($rows, &$seen) {
            foreach ($rows as $t) {
                $body = collect($t['components'] ?? [])->firstWhere('type', 'BODY')['text'] ?? '';
                $header = collect($t['components'] ?? [])->firstWhere('type', 'HEADER')['format'] ?? null;
                preg_match_all('/\{\{\s*(\d+)\s*\}\}/', (string) $body, $m);
                $tpl = WhatsAppTemplate::updateOrCreate(
                    ['name' => $t['name'], 'language' => $t['language']],
                    ['category' => $t['category'] ?? null, 'status' => $t['status'] ?? null, 'body' => $body,
                        'params_count' => $m[1] ? max(array_map('intval', $m[1])) : 0, 'header_format' => $header, 'synced_at' => now()]
                );
                $seen[] = $tpl->id;
            }
            WhatsAppTemplate::whereNotIn('id', $seen ?: [0])->delete();
        });

        return count($seen);
    }

    /** Varianta șablonului în limba destinatarului (altfel română, altfel prima aprobată). */
    public function templateFor(string $name, string $lang): ?WhatsAppTemplate
    {
        $variants = WhatsAppTemplate::where('name', $name)->where('status', 'APPROVED')->get();

        return $variants->first(fn ($t) => $t->shortLanguage() === $lang)
            ?? $variants->first(fn ($t) => $t->shortLanguage() === 'ro')
            ?? $variants->first();
    }

    /** @return list<string> parametrii {{1}}, {{2}}… pentru destinatar ({name} = prenumele lui) */
    public function paramsFor(WhatsAppCampaign $campaign, WhatsAppTemplate $tpl, string $name): array
    {
        $lang = $tpl->shortLanguage() === 'hu' ? 'hu' : 'ro';
        $values = $campaign->params[$lang] ?? $campaign->params['ro'] ?? [];
        $fallback = $lang === 'hu' ? 'Kedves barátunk' : 'prietene';
        $out = [];
        for ($i = 0; $i < $tpl->params_count; $i++) {
            $v = trim((string) ($values[$i] ?? ''));
            $out[] = str_replace('{name}', $name !== '' ? $name : $fallback, $v !== '' ? $v : ($i === 0 ? '{name}' : '-'));
        }

        return $out;
    }

    /** Textul care va ajunge la destinatar (previzualizare). */
    public function preview(WhatsAppCampaign $campaign, string $lang, string $name): ?string
    {
        $tpl = $this->templateFor($campaign->template_name, $lang);
        if (! $tpl) {
            return null;
        }
        $params = $this->paramsFor($campaign, $tpl, $name);

        return preg_replace_callback('/\{\{\s*(\d+)\s*\}\}/', fn ($m) => $params[(int) $m[1] - 1] ?? $m[0], (string) $tpl->body);
    }

    // ---- Campanii --------------------------------------------------------------------------------

    public function start(WhatsAppCampaign $campaign, User $by): int
    {
        if (! $campaign->isDraft()) {
            return 0;
        }
        $recipients = $this->resolve($campaign->audience, $campaign->event_id);
        DB::transaction(function () use ($campaign, $recipients) {
            foreach ($recipients->chunk(500) as $chunk) {
                WhatsAppMessage::insertOrIgnore($chunk->map(fn ($r) => $r + [
                    'whatsapp_campaign_id' => $campaign->id, 'direction' => 'out', 'status' => 'queued', 'created_at' => now(), 'updated_at' => now(),
                ])->values()->all());
            }
            $campaign->forceFill([
                'status' => $recipients->isEmpty() ? 'sent' : 'sending', 'recipients_count' => $recipients->count(),
                'started_at' => now(), 'finished_at' => $recipients->isEmpty() ? now() : null,
            ])->save();
        });
        AuditLogger::log('whatsapp_campaign.started', $campaign, [], ['audience' => $campaign->audience, 'recipients' => $recipients->count()], $by->id);

        return $recipients->count();
    }

    /** Pas din cron: trimite în limita pe oră (și cel mult $seconds secunde). */
    public function tick(int $seconds = 15): int
    {
        if (! WhatsAppClient::configured()) {
            return 0;
        }
        $perHour = max(1, (int) Settings::get('whatsapp.hourly_limit', 100));
        $sentLastHour = WhatsAppMessage::where('direction', 'out')->whereNotNull('sent_at')->where('sent_at', '>=', now()->subHour())->count();
        $budget = min($perHour - $sentLastHour, (int) ceil($perHour / 60) * 2);
        if ($budget <= 0) {
            return 0;
        }
        $deadline = microtime(true) + $seconds;
        $sent = 0;
        foreach (WhatsAppCampaign::where('status', 'sending')->orderBy('started_at')->get() as $campaign) {
            foreach ($campaign->messages()->where('status', 'queued')->orderBy('id')->limit($budget - $sent)->get() as $m) {
                if (microtime(true) > $deadline) {
                    break 2;
                }
                $sent += $this->deliver($campaign, $m) ? 1 : 0;
            }
            $this->refreshCounts($campaign);
            if ($sent >= $budget) {
                break;
            }
        }

        return $sent;
    }

    public function deliver(WhatsAppCampaign $campaign, WhatsAppMessage $m): bool
    {
        $m->increment('attempts');
        $tpl = $this->templateFor($campaign->template_name, $m->language);
        if (! $tpl) {
            $m->forceFill(['status' => 'failed', 'error' => __('Șablonul nu mai este aprobat în Meta.')])->save();

            return false;
        }
        try {
            $wamid = $this->client->sendTemplate($m->phone, $tpl->name, $tpl->language, $this->paramsFor($campaign, $tpl, (string) $m->name), strtoupper((string) $tpl->category) === 'MARKETING');
            $m->forceFill(['status' => 'sent', 'wamid' => $wamid, 'sent_at' => now(), 'error' => null, 'error_code' => null,
                'body' => $this->preview($campaign, $m->language, (string) $m->name)])->save();

            return true;
        } catch (WhatsAppException $e) {
            $this->recordFailure($m, $e->errorCode, $e->getMessage());
        } catch (Throwable $e) {
            $this->recordFailure($m, '0', $e->getMessage());
        }

        return false;
    }

    protected function recordFailure(WhatsAppMessage $m, string $code, string $message): void
    {
        $retry = in_array($code, self::TRANSIENT, true) && $m->attempts < 3;
        $m->forceFill([
            'status' => $retry ? 'queued' : 'failed', 'error_code' => $code,
            'error' => mb_substr(trim((WhatsAppException::explain($code) ?? '').' '.$message), 0, 1000),
        ])->save();
        $this->applyErrorConsequences($m->phone, $code);
    }

    /** 131026 → numărul nu are WhatsApp; 131050 → persoana a oprit marketingul. */
    protected function applyErrorConsequences(string $phone, string $code): void
    {
        if ($code === '131026') {
            User::where('phone_key', $phone)->update(['whatsapp_status' => 'invalid', 'whatsapp_status_at' => now()]);
        } elseif ($code === '131050') {
            $this->optOut($phone, 'whatsapp_meta_stop');
        }
    }

    public function refreshCounts(WhatsAppCampaign $campaign): void
    {
        $c = $campaign->messages()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $delivered = (int) ($c['delivered'] ?? 0) + (int) ($c['read'] ?? 0);
        $campaign->forceFill([
            'sent_count' => (int) ($c['sent'] ?? 0) + $delivered, 'delivered_count' => $delivered,
            'read_count' => (int) ($c['read'] ?? 0), 'failed_count' => (int) ($c['failed'] ?? 0),
        ]);
        if ($campaign->status === 'sending' && (int) ($c['queued'] ?? 0) === 0) {
            $campaign->forceFill(['status' => 'sent', 'finished_at' => now()]);
        }
        $campaign->save();
    }

    /** Test: șablonul campaniei, imediat, la numărul celui care testează (RO și HU, dacă există ambele). */
    public function sendTest(WhatsAppCampaign $campaign, User $to): int
    {
        $phone = Phone::key($to->phone) ?? throw new \RuntimeException(__('Contul tău nu are număr de telefon.'));
        $n = 0;
        foreach (['ro', 'hu'] as $lang) {
            $tpl = $this->templateFor($campaign->template_name, $lang);
            if (! $tpl || ($lang === 'hu' && $tpl->shortLanguage() !== 'hu')) {
                continue;
            }
            $wamid = $this->client->sendTemplate($phone, $tpl->name, $tpl->language, $this->paramsFor($campaign, $tpl, (string) $to->first_name), strtoupper((string) $tpl->category) === 'MARKETING');
            WhatsAppMessage::create(['direction' => 'out', 'phone' => $phone, 'name' => $to->first_name, 'language' => $lang, 'user_id' => $to->id,
                'status' => 'sent', 'wamid' => $wamid, 'sent_at' => now(), 'body' => '[TEST] '.$this->preview($campaign, $lang, (string) $to->first_name)]);
            $n++;
        }

        return $n;
    }

    // ---- Mesaje primite, răspunsuri, webhook ------------------------------------------------------

    /** Răspuns liber către un client care ne-a scris în ultimele 24 de ore. */
    public function reply(string $phone, string $text, User $by): WhatsAppMessage
    {
        $last = WhatsAppMessage::where('direction', 'in')->where('phone', $phone)->latest('id')->first();
        if (! $last || $last->created_at->lt(now()->subHours(24))) {
            throw new \RuntimeException(__('Au trecut peste 24 de ore de la ultimul mesaj al clientului: răspunsul liber nu mai e permis, folosiți un șablon.'));
        }
        $wamid = $this->client->sendText($phone, $text);
        WhatsAppMessage::where('direction', 'in')->where('phone', $phone)->whereNull('handled_at')->update(['handled_at' => now()]);
        AuditLogger::log('whatsapp.reply', null, [], ['phone' => $phone], $by->id);

        return WhatsAppMessage::create(['direction' => 'out', 'phone' => $phone, 'name' => $last->name, 'language' => $last->language,
            'user_id' => $last->user_id, 'producer_id' => $last->producer_id, 'status' => 'sent', 'wamid' => $wamid, 'sent_at' => now(), 'body' => $text]);
    }

    /** Payload-ul webhook-ului Meta: statusuri ale mesajelor trimise + mesaje primite. */
    public function handleWebhook(array $payload): void
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'] ?? [];
                foreach ($value['statuses'] ?? [] as $s) {
                    $this->applyStatus($s);
                }
                $names = collect($value['contacts'] ?? [])->mapWithKeys(fn ($c) => [(string) ($c['wa_id'] ?? '') => $c['profile']['name'] ?? null]);
                foreach ($value['messages'] ?? [] as $msg) {
                    $this->receive($msg, $names->get((string) ($msg['from'] ?? '')));
                }
            }
        }
    }

    protected function applyStatus(array $s): void
    {
        $m = isset($s['id']) ? WhatsAppMessage::where('wamid', $s['id'])->first() : null;
        if (! $m) {
            return;
        }
        $status = (string) ($s['status'] ?? '');
        $at = isset($s['timestamp']) ? Carbon::createFromTimestamp((int) $s['timestamp']) : now();
        if ($status === 'failed') {
            $code = (string) ($s['errors'][0]['code'] ?? '0');
            $m->forceFill(['status' => 'failed', 'error_code' => $code,
                'error' => mb_substr(trim((WhatsAppException::explain($code) ?? '').' '.($s['errors'][0]['title'] ?? '')), 0, 1000)])->save();
            $this->applyErrorConsequences($m->phone, $code);
        } elseif (isset(WhatsAppMessage::RANK[$status]) && WhatsAppMessage::RANK[$status] > (WhatsAppMessage::RANK[$m->status] ?? -1)) {
            $m->forceFill(['status' => $status] + match ($status) {
                'delivered' => ['delivered_at' => $at],
                'read' => ['read_at' => $at, 'delivered_at' => $m->delivered_at ?? $at],
                default => [],
            })->save();
            if (in_array($status, ['delivered', 'read'], true)) {
                User::where('phone_key', $m->phone)->update(['whatsapp_status' => 'valid', 'whatsapp_status_at' => now()]);
            }
        }
        if ($m->campaign) {
            $this->refreshCounts($m->campaign);
        }
    }

    protected function receive(array $msg, ?string $profileName): void
    {
        $phone = Phone::key((string) ($msg['from'] ?? ''));
        if (! $phone || empty($msg['id'])) {
            return;
        }
        $text = $msg['text']['body'] ?? $msg['button']['text'] ?? $msg['interactive']['button_reply']['title'] ?? '['.($msg['type'] ?? 'mesaj').']';
        $user = User::where('phone_key', $phone)->whereNull('anonymized_at')->first();
        $producer = Producer::where('user_id', $user?->id)->first();
        WhatsAppMessage::firstOrCreate(['wamid' => $msg['id']], [
            'direction' => 'in', 'phone' => $phone, 'name' => $user?->name ?? $profileName, 'language' => $user?->preferredLanguage()->value ?? 'ro',
            'user_id' => $user?->id, 'producer_id' => $producer?->id, 'status' => 'received', 'body' => mb_substr((string) $text, 0, 4000),
        ]);
        User::where('phone_key', $phone)->update(['whatsapp_status' => 'valid', 'whatsapp_status_at' => now()]);
        $normalized = mb_strtolower(trim((string) $text, " \t\n\r.!"));
        if (in_array($normalized, self::STOP_WORDS, true)) {
            $this->optOut($phone, 'whatsapp_stop');
        }
    }

    /** Scoate numărul din campaniile WhatsApp: retrage acordul cumpărătorilor și bifa producătorilor. */
    public function optOut(string $phone, string $source): void
    {
        foreach (User::where('phone_key', $phone)->where('whatsapp_consent', true)->get() as $u) {
            $u->forceFill(['whatsapp_consent' => false])->save();
            Consent::create(['user_id' => $u->id, 'email' => $u->email, 'type' => ConsentType::Whatsapp,
                'version' => config('autentik.legal_versions.whatsapp'), 'granted' => false, 'revoked_at' => now(), 'source' => $source]);
        }
        Producer::where('whatsapp_opt_in', true)->get(['id', 'phone', 'user_id'])
            ->filter(fn ($p) => Phone::key($p->phone) === $phone || Phone::key($p->user?->phone) === $phone)
            ->each(fn ($p) => Producer::whereKey($p->id)->update(['whatsapp_opt_in' => false]));
        WhatsAppMessage::where('phone', $phone)->where('status', 'queued')->update(['status' => 'failed', 'error' => __('Persoana a cerut oprirea mesajelor (STOP).')]);
    }

    /** Acordul pentru WhatsApp dat sau retras (cont, înscriere, CRM): consemnat ca orice acord GDPR. */
    public static function setConsent(User $user, bool $granted, string $source, ?string $ip = null): void
    {
        if ((bool) $user->whatsapp_consent === $granted) {
            return;
        }
        Consent::create(['user_id' => $user->id, 'email' => $user->email, 'type' => ConsentType::Whatsapp,
            'version' => config('autentik.legal_versions.whatsapp'), 'granted' => $granted, 'revoked_at' => $granted ? null : now(),
            'ip_address' => $ip, 'source' => $source]);
        $user->forceFill(['whatsapp_consent' => $granted])->save();
    }
}
