<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WhatsAppCampaign;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\WhatsApp\WhatsAppClient;
use App\Services\WhatsApp\WhatsAppService;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Integrarea WhatsApp (Meta Cloud API simulat): setări, șabloane, acord, campanii, webhook, STOP, numere fără WhatsApp. */
class WhatsAppTest extends TestCase
{
    use RefreshDatabase;

    protected function configure(): void
    {
        Settings::setMany([
            'whatsapp.phone_number_id' => '1234567890', 'whatsapp.waba_id' => '9876543210',
            'whatsapp.token' => Crypt::encryptString('EAAtest'), 'whatsapp.app_secret' => Crypt::encryptString('secret123'),
            'whatsapp.verify_token' => 'verif-abc', 'whatsapp.hourly_limit' => '600',
        ]);
    }

    protected function fakeMeta(array $failFor = []): void
    {
        $n = 0;
        Http::fake([
            'graph.facebook.com/*/message_templates*' => Http::response(['data' => [
                ['name' => 'targ_noutati', 'language' => 'ro', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => [['type' => 'BODY', 'text' => 'Bună, {{1}}! Ne vedem sâmbătă, {{2}}, la Autentik Market.']]],
                ['name' => 'targ_noutati', 'language' => 'hu', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => [['type' => 'BODY', 'text' => 'Szia {{1}}! Szombaton, {{2}}, várunk az Autentik Marketen.']]],
                ['name' => 'in_asteptare', 'language' => 'ro', 'status' => 'PENDING', 'category' => 'MARKETING', 'components' => [['type' => 'BODY', 'text' => 'x']]],
            ], 'paging' => ['cursors' => ['after' => 'X']]]),
            'graph.facebook.com/*/1234567890/*' => function (Request $r) use ($failFor, &$n) {
                if (in_array($r['to'] ?? '', $failFor, true)) {
                    return Http::response(['error' => ['message' => 'Message undeliverable', 'code' => 131026]], 400);
                }

                return Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.'.(++$n)]]]);
            },
            'graph.facebook.com/*/1234567890*' => Http::response(['display_phone_number' => '+40 700 000 000', 'verified_name' => 'Autentik Market', 'quality_rating' => 'GREEN']),
        ]);
    }

    public function test_settings_connection_and_template_sync(): void
    {
        $this->fakeMeta();
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('crm.whatsapp.index', ['tab' => 'settings']))->assertOk()->assertSee(route('webhooks.whatsapp'));
        $this->put(route('crm.whatsapp.settings'), ['phone_number_id' => '1234567890', 'waba_id' => '9876543210', 'api_version' => 'v23.0',
            'token' => 'EAAsecret', 'app_secret' => 'appsecret', 'hourly_limit' => 100])->assertSessionHasNoErrors();
        $this->assertNotSame('EAAsecret', Settings::get('whatsapp.token'), 'token-ul se păstrează criptat');
        // salvare fără token: rămâne cel vechi
        $this->put(route('crm.whatsapp.settings'), ['phone_number_id' => '1234567890', 'waba_id' => '9876543210', 'api_version' => 'v23.0', 'hourly_limit' => 100]);
        $this->assertSame('EAAsecret', WhatsAppClient::secret('token'));

        $this->post(route('crm.whatsapp.settings.test'))->assertSessionHas('success', fn ($m) => str_contains($m, 'Autentik Market'));
        $this->post(route('crm.whatsapp.templates.sync'))->assertSessionHas('success');
        $this->assertSame(3, WhatsAppTemplate::count());
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer EAAsecret'));

        // organizatorul (fără settings.manage) vede campaniile, nu și setările
        $this->actingAs($this->admin('organizer'))->put(route('crm.whatsapp.settings'), ['api_version' => 'v23.0', 'hourly_limit' => 100])->assertForbidden();
    }

    public function test_campaign_reaches_only_consenting_numbers_and_marks_numbers_without_whatsapp(): void
    {
        $this->configure();
        $this->fakeMeta(failFor: ['40740000002']);
        app(WhatsAppService::class)->syncTemplates();

        $ana = User::factory()->withRole('visitor')->create(['phone' => '0740 000 001', 'preferred_language' => 'ro', 'whatsapp_consent' => true, 'first_name' => 'Ana']);
        $noWa = User::factory()->withRole('visitor')->create(['phone' => '0740000002', 'whatsapp_consent' => true]);
        $eva = User::factory()->withRole('visitor')->create(['phone' => '+36 30 123 4567', 'preferred_language' => 'hu', 'whatsapp_consent' => true, 'first_name' => 'Éva']);
        User::factory()->withRole('visitor')->create(['phone' => '0740000004', 'whatsapp_consent' => false]);
        $p = $this->approvedProducer();
        $p->update(['phone' => '0751 111 222', 'whatsapp_opt_in' => true]);

        $this->actingAs($this->admin('organizer'))->post(route('crm.whatsapp.store'), [
            'name' => 'Târg decembrie', 'template_name' => 'targ_noutati', 'audience' => 'buyers',
            'params_ro' => ['{name}', '13 decembrie'], 'params_hu' => ['{name}', 'december 13'],
        ])->assertSessionHasNoErrors();
        $campaign = WhatsAppCampaign::firstOrFail();
        $this->get(route('crm.whatsapp.show', $campaign))->assertOk()->assertSee('Ne vedem sâmbătă, 13 decembrie')->assertSee('3');

        $this->post(route('crm.whatsapp.start', $campaign))->assertSessionHas('success');
        $sent = app(WhatsAppService::class)->tick();
        $this->assertSame(2, $sent);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/messages') && $r['to'] === '36301234567'
            && $r['template']['language']['code'] === 'hu' && $r['template']['components'][0]['parameters'][0]['text'] === 'Éva'
            && $r['template']['components'][0]['parameters'][1]['text'] === 'december 13');
        $this->assertSame('invalid', $noWa->fresh()->whatsapp_status, '131026 → numărul nu are WhatsApp');
        $this->assertFalse(app(WhatsAppService::class)->resolve('buyers')->has('40740000002'), 'exclus din campaniile următoare');
        $this->assertSame(['sent', 1], [$campaign->fresh()->status, $campaign->fresh()->failed_count]);

        // producătorii care acceptă WhatsApp
        $this->assertTrue(app(WhatsAppService::class)->resolve('producers')->has('40751111222'));
    }

    public function test_webhook_verification_signature_statuses_replies_and_stop(): void
    {
        $this->configure();
        $this->fakeMeta();
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=verif-abc&hub.challenge=12345')->assertOk()->assertSeeText('12345');
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=gresit&hub.challenge=1')->assertForbidden();

        $buyer = User::factory()->withRole('visitor')->create(['phone' => '0740 000 001', 'whatsapp_consent' => true]);
        $msg = WhatsAppMessage::create(['direction' => 'out', 'phone' => '40740000001', 'status' => 'sent', 'wamid' => 'wamid.A', 'sent_at' => now()]);

        $post = function (array $value, string $secret = 'secret123') {
            $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [['field' => 'messages', 'value' => $value]]]]]);

            return $this->call('POST', '/webhooks/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret)], $body);
        };
        $post(['statuses' => [['id' => 'wamid.A', 'status' => 'read', 'timestamp' => (string) now()->timestamp]]], 'alt-secret')->assertForbidden();
        $post(['statuses' => [['id' => 'wamid.A', 'status' => 'read', 'timestamp' => (string) now()->timestamp]]])->assertOk();
        $post(['statuses' => [['id' => 'wamid.A', 'status' => 'delivered', 'timestamp' => (string) now()->timestamp]]])->assertOk();
        $this->assertSame('read', $msg->fresh()->status, 'un status întârziat nu dă înapoi');
        $this->assertSame('valid', $buyer->fresh()->whatsapp_status);

        // clientul răspunde → apare în CRM; răspundem în fereastra de 24 de ore
        $post(['contacts' => [['wa_id' => '40740000001', 'profile' => ['name' => 'Ana']]], 'messages' => [['from' => '40740000001', 'id' => 'wamid.IN1', 'type' => 'text', 'text' => ['body' => 'La ce oră începe?']]]])->assertOk();
        $this->actingAs($this->admin('organizer'))->get(route('crm.whatsapp.index', ['tab' => 'inbox']))->assertSee('La ce oră începe?');
        $this->post(route('crm.whatsapp.reply'), ['phone' => '40740000001', 'text' => 'De la 8:00!'])->assertSessionHas('success');
        Http::assertSent(fn (Request $r) => ($r['type'] ?? null) === 'text' && $r['text']['body'] === 'De la 8:00!');

        // STOP → acordul se retrage și se consemnează
        $post(['messages' => [['from' => '40740000001', 'id' => 'wamid.IN2', 'type' => 'text', 'text' => ['body' => 'STOP']]]])->assertOk();
        $this->assertFalse($buyer->fresh()->whatsapp_consent);
        $this->assertDatabaseHas('consents', ['user_id' => $buyer->id, 'type' => 'whatsapp', 'granted' => false, 'source' => 'whatsapp_stop']);
    }

    public function test_buyer_gives_whatsapp_consent_in_account(): void
    {
        $buyer = $this->visitor();
        $buyer->update(['phone' => null]);
        $this->actingAs($buyer)->put(route('account.consents'), ['whatsapp_consent' => '1'])->assertSessionHas('error');
        $buyer->update(['phone' => '0740 123 456']);
        $this->put(route('account.consents'), ['whatsapp_consent' => '1'])->assertSessionHas('success');
        $this->assertTrue($buyer->fresh()->whatsapp_consent);
        $this->assertDatabaseHas('consents', ['user_id' => $buyer->id, 'type' => 'whatsapp', 'granted' => true, 'source' => 'profile']);
    }
}
