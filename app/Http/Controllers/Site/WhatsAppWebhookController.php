<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Services\WhatsApp\WhatsAppClient;
use App\Services\WhatsApp\WhatsAppService;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Webhook Meta (WhatsApp): verificarea la configurare (GET) și notificările (POST): statusurile mesajelor
 * trimise și mesajele primite. POST-urile sunt acceptate doar cu semnătura X-Hub-Signature-256 (App Secret).
 */
class WhatsAppWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        $expected = (string) Settings::get('whatsapp.verify_token', '');
        if ($request->query('hub_mode') === 'subscribe' && $expected !== '' && hash_equals($expected, (string) $request->query('hub_verify_token'))) {
            return response((string) $request->query('hub_challenge'), 200, ['Content-Type' => 'text/plain']);
        }

        return response('Forbidden', 403);
    }

    public function receive(Request $request, WhatsAppService $whatsapp): Response
    {
        $secret = WhatsAppClient::secret('app_secret');
        $signature = (string) $request->header('X-Hub-Signature-256');
        if ($secret === '' || ! hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), $signature)) {
            return response('Invalid signature', 403);
        }
        try {
            $whatsapp->handleWebhook((array) $request->json()->all());
        } catch (Throwable $e) {
            // Meta reîncearcă la orice răspuns diferit de 200 (până la 7 zile): logăm și confirmăm primirea.
            Log::error('Webhook WhatsApp: '.$e->getMessage());
        }

        return response('OK', 200);
    }
}
