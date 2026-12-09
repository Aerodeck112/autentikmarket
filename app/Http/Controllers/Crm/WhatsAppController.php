<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\User;
use App\Models\WhatsAppCampaign;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\AuditLogger;
use App\Services\WhatsApp\WhatsAppClient;
use App\Services\WhatsApp\WhatsAppException;
use App\Services\WhatsApp\WhatsAppService;
use App\Support\Phone;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

/** CRM → WhatsApp: campanii din șabloane aprobate, mesaje primite (cu răspuns), șabloane, setări. */
class WhatsAppController extends Controller
{
    public function __construct(protected WhatsAppService $whatsapp) {}

    public function index(Request $request): View
    {
        $tab = in_array($request->input('tab'), ['campaigns', 'inbox', 'templates', 'settings'], true) ? $request->input('tab') : 'campaigns';
        if ($tab === 'settings' && ! $request->user()->can('settings.manage')) {
            $tab = 'campaigns';
        }
        if (! Settings::get('whatsapp.verify_token')) {
            Settings::set('whatsapp.verify_token', Str::random(32), 'whatsapp');
        }

        return view('crm.whatsapp.index', [
            'tab' => $tab,
            'configured' => WhatsAppClient::configured(),
            'campaigns' => WhatsAppCampaign::with(['creator', 'event'])->latest('id')->paginate(20),
            'inbox' => WhatsAppMessage::where('direction', 'in')->with(['user', 'producer'])->latest('id')->limit(100)->get(),
            'unhandled' => WhatsAppMessage::where('direction', 'in')->whereNull('handled_at')->count(),
            'templates' => WhatsAppTemplate::orderBy('name')->orderBy('language')->get(),
            'consenting' => User::where('whatsapp_consent', true)->whereNotNull('phone_key')->count(),
            'invalid' => User::where('whatsapp_status', 'invalid')->count(),
        ]);
    }

    // ---- Setări ----------------------------------------------------------------------------------

    public function settings(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403);
        $data = $request->validate([
            'phone_number_id' => ['nullable', 'regex:/^\d{5,30}$/'],
            'waba_id' => ['nullable', 'regex:/^\d{5,30}$/'],
            'api_version' => ['required', 'regex:/^v\d{2,3}\.\d$/'],
            'token' => ['nullable', 'string', 'max:1000'],
            'app_secret' => ['nullable', 'string', 'max:200'],
            'hourly_limit' => ['required', 'integer', 'min:10', 'max:10000'],
            'use_mm_api' => ['nullable', 'boolean'],
        ]);
        Settings::setMany([
            'whatsapp.phone_number_id' => (string) ($data['phone_number_id'] ?? ''),
            'whatsapp.waba_id' => (string) ($data['waba_id'] ?? ''),
            'whatsapp.api_version' => $data['api_version'],
            'whatsapp.hourly_limit' => (string) $data['hourly_limit'],
            'whatsapp.use_mm_api' => $request->boolean('use_mm_api') ? '1' : '0',
        ], 'whatsapp');
        // Goale = rămân cele salvate (nu sunt afișate niciodată înapoi).
        foreach (['token', 'app_secret'] as $k) {
            if (! empty($data[$k])) {
                Settings::set("whatsapp.{$k}", Crypt::encryptString(trim($data[$k])), 'whatsapp');
            }
        }
        AuditLogger::log('whatsapp.settings_updated', null, [], ['token_changed' => ! empty($data['token']), 'secret_changed' => ! empty($data['app_secret'])]);

        return redirect()->route('crm.whatsapp.index', ['tab' => 'settings'])->with('success', __('Setările WhatsApp au fost salvate.'));
    }

    public function testConnection(WhatsAppClient $client): RedirectResponse
    {
        try {
            $info = $client->phoneInfo();
        } catch (Throwable $e) {
            return back()->with('error', $this->explain($e));
        }

        return back()->with('success', __('Conexiune reușită: :n (:v), calitate: :q.', [
            'n' => $info['display_phone_number'] ?? '?', 'v' => $info['verified_name'] ?? '?', 'q' => $info['quality_rating'] ?? '?',
        ]));
    }

    public function syncTemplates(): RedirectResponse
    {
        try {
            $n = $this->whatsapp->syncTemplates();
        } catch (Throwable $e) {
            return back()->with('error', $this->explain($e));
        }

        return redirect()->route('crm.whatsapp.index', ['tab' => 'templates'])->with('success', __('Șabloane sincronizate: :n.', ['n' => $n]));
    }

    // ---- Campanii --------------------------------------------------------------------------------

    public function create(Request $request): View
    {
        $campaign = new WhatsAppCampaign(['audience' => 'buyers', 'params' => ['ro' => ['{name}'], 'hu' => ['{name}']]]);
        if ($from = WhatsAppCampaign::find($request->integer('copy'))) {
            $campaign->fill($from->only(['template_name', 'params', 'audience', 'event_id']) + ['name' => $from->name.' ('.__('copie').')']);
        }

        return view('crm.whatsapp.form', ['campaign' => $campaign] + $this->formOptions());
    }

    public function store(Request $request): RedirectResponse
    {
        $campaign = new WhatsAppCampaign($this->validated($request));
        $campaign->created_by = $request->user()->id;
        $campaign->save();

        return redirect()->route('crm.whatsapp.show', $campaign)->with('success', __('Campania WhatsApp a fost salvată ca ciornă. Trimite-ți un test, apoi pornește trimiterea.'));
    }

    public function show(WhatsAppCampaign $campaign): View
    {
        $recipients = $campaign->isDraft() ? $this->whatsapp->resolve($campaign->audience, $campaign->event_id) : null;

        return view('crm.whatsapp.show', [
            'campaign' => $campaign,
            'preview' => ['ro' => $this->whatsapp->preview($campaign, 'ro', request()->user()->first_name), 'hu' => $this->whatsapp->preview($campaign, 'hu', request()->user()->first_name)],
            'audienceCount' => $recipients ? $recipients->count() : $campaign->recipients_count,
            'byLanguage' => $recipients ? $recipients->countBy('language') : $campaign->messages()->selectRaw('language, count(*) as n')->groupBy('language')->pluck('n', 'language'),
            'failed' => $campaign->messages()->where('status', 'failed')->latest('id')->limit(50)->get(),
            'noWhatsapp' => $campaign->messages()->where('error_code', '131026')->count(),
            'configured' => WhatsAppClient::configured(),
            'hourlyLimit' => (int) Settings::get('whatsapp.hourly_limit', 100),
            'template' => $this->whatsapp->templateFor($campaign->template_name, 'ro'),
        ]);
    }

    public function edit(WhatsAppCampaign $campaign): View|RedirectResponse
    {
        if (! $campaign->isDraft()) {
            return redirect()->route('crm.whatsapp.show', $campaign)->with('error', __('Doar o ciornă se poate modifica. Folosește „Copiază” pentru o campanie nouă.'));
        }

        return view('crm.whatsapp.form', ['campaign' => $campaign] + $this->formOptions());
    }

    public function update(Request $request, WhatsAppCampaign $campaign): RedirectResponse
    {
        abort_unless($campaign->isDraft(), 403);
        $campaign->update($this->validated($request));

        return redirect()->route('crm.whatsapp.show', $campaign)->with('success', __('Campania a fost actualizată.'));
    }

    public function destroy(WhatsAppCampaign $campaign): RedirectResponse
    {
        abort_unless($campaign->isDraft(), 403);
        $campaign->delete();

        return redirect()->route('crm.whatsapp.index')->with('success', __('Ciorna a fost ștearsă.'));
    }

    public function test(Request $request, WhatsAppCampaign $campaign): RedirectResponse
    {
        try {
            $n = $this->whatsapp->sendTest($campaign, $request->user());
        } catch (Throwable $e) {
            return back()->with('error', $this->explain($e));
        }

        return back()->with('success', __('Am trimis :n mesaj(e) de test pe WhatsApp la :p.', ['n' => $n, 'p' => $request->user()->phone]));
    }

    public function start(Request $request, WhatsAppCampaign $campaign): RedirectResponse
    {
        abort_unless($campaign->isDraft(), 403);
        if (! WhatsAppClient::configured()) {
            return back()->with('error', __('WhatsApp nu este configurat (CRM → WhatsApp → Setări).'));
        }
        $n = $this->whatsapp->start($campaign, $request->user());

        return back()->with('success', $n
            ? __('Trimiterea a pornit către :n numere. Mesajele pleacă treptat (maximum :h pe oră), prin cron.', ['n' => $n, 'h' => (int) Settings::get('whatsapp.hourly_limit', 100)])
            : __('Publicul ales nu are niciun destinatar; campania nu a trimis nimic.'));
    }

    public function pause(WhatsAppCampaign $campaign): RedirectResponse
    {
        $campaign->forceFill(['status' => $campaign->status === 'sending' ? 'paused' : ($campaign->status === 'paused' ? 'sending' : $campaign->status)])->save();

        return back()->with('success', $campaign->status === 'paused' ? __('Trimiterea a fost oprită temporar.') : __('Trimiterea a fost reluată.'));
    }

    public function cancel(WhatsAppCampaign $campaign): RedirectResponse
    {
        if (in_array($campaign->status, ['sending', 'paused'], true)) {
            $campaign->messages()->where('status', 'queued')->delete();
            $campaign->forceFill(['status' => 'cancelled', 'finished_at' => now()])->save();
            $this->whatsapp->refreshCounts($campaign);
        }

        return back()->with('success', __('Campania a fost anulată; mesajele netrimise au fost scoase din coadă.'));
    }

    public function sendNow(): RedirectResponse
    {
        return back()->with('success', __('Trimise acum: :n.', ['n' => $this->whatsapp->tick(25)]));
    }

    // ---- Mesaje primite --------------------------------------------------------------------------

    public function reply(Request $request): RedirectResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:20'], 'text' => ['required', 'string', 'max:4000']]);
        try {
            $this->whatsapp->reply((string) Phone::key($data['phone']), $data['text'], $request->user());
        } catch (Throwable $e) {
            return back()->with('error', $this->explain($e));
        }

        return back()->with('success', __('Răspunsul a fost trimis pe WhatsApp.'));
    }

    public function handled(WhatsAppMessage $message): RedirectResponse
    {
        abort_unless($message->direction === 'in', 404);
        WhatsAppMessage::where('direction', 'in')->where('phone', $message->phone)->whereNull('handled_at')->update(['handled_at' => now()]);

        return back();
    }

    // ---- utilitare -------------------------------------------------------------------------------

    protected function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'template_name' => ['required', 'string', Rule::exists('whatsapp_templates', 'name')->where('status', 'APPROVED')],
            'params_ro' => ['nullable', 'array', 'max:10'],
            'params_ro.*' => ['nullable', 'string', 'max:500'],
            'params_hu' => ['nullable', 'array', 'max:10'],
            'params_hu.*' => ['nullable', 'string', 'max:500'],
            'audience' => ['required', Rule::in(array_keys(WhatsAppService::AUDIENCES))],
            'event_id' => ['nullable', 'integer', 'exists:events,id', Rule::requiredIf(fn () => WhatsAppService::needsEvent((string) $request->input('audience')))],
        ], ['event_id.required' => __('Alege ediția pentru acest public.'), 'template_name.exists' => __('Alege un șablon aprobat în Meta (sincronizează șabloanele).')]);

        return [
            'name' => $data['name'], 'template_name' => $data['template_name'], 'audience' => $data['audience'],
            'event_id' => WhatsAppService::needsEvent($data['audience']) ? $data['event_id'] : null,
            'params' => ['ro' => array_values($data['params_ro'] ?? []), 'hu' => array_values($data['params_hu'] ?? [])],
        ];
    }

    protected function formOptions(): array
    {
        return [
            'templates' => WhatsAppTemplate::where('status', 'APPROVED')->orderBy('name')->get()->groupBy('name'),
            'events' => Event::whereNotIn('status', ['draft', 'cancelled'])->orderByDesc('event_date')->limit(200)->get()->mapWithKeys(fn ($e) => [$e->id => $e->shortLabel()])->all(),
        ];
    }

    protected function explain(Throwable $e): string
    {
        if ($e instanceof WhatsAppException) {
            return trim((WhatsAppException::explain($e->errorCode) ?? __('Eroare WhatsApp.')).' '.__('Detaliu tehnic: :m', ['m' => '['.$e->errorCode.'] '.Str::limit($e->getMessage(), 250)]));
        }

        return $e->getMessage();
    }
}
