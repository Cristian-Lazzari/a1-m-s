<?php

namespace Tests\Feature\Hub;

use App\Models\WaAccount;
use App\Models\WaDelivery;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/**
 * Numeri già attivi sull'app WhatsApp Business ("coexistence"): restano
 * nell'app del ristoratore e l'hub li usa per i promemoria.
 */
class CoexistenceTest extends HubTestCase
{
    private function fakeMeta(bool $onBizApp, array $sync = []): void
    {
        Http::fake(array_merge([
            'graph.facebook.com/*/oauth/access_token*' => Http::response(['access_token' => 'biz-token']),
            'graph.facebook.com/*/555/subscribed_apps' => Http::response(['success' => true]),
            'graph.facebook.com/*/777/register' => Http::response(['success' => true]),
            'graph.facebook.com/*/777/smb_app_data' => Http::sequence()
                ->push(['messaging_product' => 'whatsapp', 'request_id' => 'req-contacts'])
                ->push(['messaging_product' => 'whatsapp', 'request_id' => 'req-history']),
            'graph.facebook.com/*/555/message_templates?*' => Http::response(['data' => []]),
            'graph.facebook.com/*/555/message_templates' => Http::response(['id' => 'tpl', 'status' => 'PENDING', 'category' => 'UTILITY']),
            'graph.facebook.com/*/777*' => Http::response([
                'display_phone_number' => '+39 0833 123456',
                'verified_name' => 'Locanda Test',
                'is_on_biz_app' => $onBizApp,
                'platform_type' => 'CLOUD_API',
            ]),
            'trattoria.test/*' => Http::response(['success' => true]),
        ], $sync));
    }

    private function connect(array $extra = []): \Illuminate\Testing\TestResponse
    {
        [, $key] = $this->tenant();
        $this->get($this->withToken($key)->postJson('/api/v1/onboarding-links')->json('url'))->assertOk();

        return $this->postJson('/whatsapp/connect/complete', [
            'code' => 'abc', 'waba_id' => '555', 'phone_number_id' => '777',
        ] + $extra);
    }

    public function test_the_signup_popup_asks_for_business_app_numbers(): void
    {
        [, $key] = $this->tenant();

        $this->get($this->withToken($key)->postJson('/api/v1/onboarding-links')->json('url'))
            ->assertOk()
            ->assertSee("featureType: 'whatsapp_business_app_onboarding'", false)
            ->assertSee('FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING')
            ->assertSee('almeno <strong>una volta ogni 14 giorni</strong>', false)
            ->assertSee('WhatsApp per Windows non è supportato');
    }

    public function test_a_business_app_number_is_not_registered_again_and_is_synced_once(): void
    {
        $this->fakeMeta(true);

        $this->connect(['business_app' => true])
            ->assertOk()
            ->assertJson(['ok' => true, 'coexistence' => true]);

        $account = WaAccount::where('phone_number_id', '777')->first();
        $this->assertSame('active', $account->status);
        $this->assertTrue($account->coexistence);
        $this->assertNull($account->pin);
        $this->assertSame('req-contacts', $account->contacts_sync_request_id);
        $this->assertSame('req-history', $account->history_sync_request_id);
        $this->assertNull($account->sync_error);

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/register'));

        // Prima i contatti, poi la cronologia: una volta ciascuno.
        $syncs = collect(Http::recorded())
            ->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/777/smb_app_data'))
            ->map(fn ($pair) => $pair[0]['sync_type'] . ':' . $pair[0]['messaging_product'])
            ->values()
            ->all();
        $this->assertSame(['smb_app_state_sync:whatsapp', 'history:whatsapp'], $syncs);
    }

    public function test_meta_saying_is_on_biz_app_is_enough_even_without_the_flag(): void
    {
        $this->fakeMeta(true);

        $this->connect()->assertOk();

        $this->assertTrue(WaAccount::first()->coexistence);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/register'));
    }

    public function test_a_dedicated_number_is_still_registered_with_a_pin_and_not_synced(): void
    {
        $this->fakeMeta(false);

        $this->connect()->assertOk()->assertJson(['coexistence' => false]);

        $account = WaAccount::first();
        $this->assertFalse($account->coexistence);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $account->pin);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/777/register'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'smb_app_data'));
    }

    public function test_a_failed_sync_does_not_undo_the_connection_but_alerts_us(): void
    {
        $this->fakeMeta(true, [
            'graph.facebook.com/*/777/smb_app_data' => Http::response(['error' => ['message' => 'Sync window expired']], 400),
        ]);

        $this->connect(['business_app' => true])->assertOk()->assertJson(['ok' => true]);

        $account = WaAccount::first();
        $this->assertSame('active', $account->status);
        $this->assertStringContainsString('Sync window expired', $account->sync_error);
        Mail::assertSent(\App\Mail\WaFailureAlertMail::class);
    }

    public function test_business_app_webhooks_are_accepted_and_not_forwarded(): void
    {
        Http::fake();
        [$tenant] = $this->tenant();
        $this->account($tenant, '1111');
        $metadata = ['display_phone_number' => '390833123456', 'phone_number_id' => '1111'];

        foreach ([
            'smb_message_echoes' => ['message_echoes' => [['from' => '390833123456', 'to' => '393331112233', 'id' => 'wamid.e', 'timestamp' => '1', 'type' => 'text', 'text' => ['body' => 'ciao']]]],
            'smb_app_state_sync' => ['state_sync' => [['type' => 'contact', 'contact' => ['full_name' => 'Luca', 'phone_number' => '393331112233'], 'action' => 'add']]],
            'history' => ['history' => [['errors' => [['code' => 2593109, 'title' => 'History sync is turned off']]]]],
        ] as $field => $value) {
            $this->signedWebhook(['entry' => [['id' => 'w1111', 'changes' => [[
                'field' => $field,
                'value' => ['messaging_product' => 'whatsapp', 'metadata' => $metadata] + $value,
            ]]]]])->assertOk();
        }

        $this->assertSame(0, WaDelivery::count());
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_partner_removed_for_inactivity_disconnects_the_number_and_tells_the_restaurant(): void
    {
        Http::fake(['*' => Http::response(['success' => true])]);
        [$tenant] = $this->tenant();
        $account = $this->account($tenant, '1111');

        $this->signedWebhook(['entry' => [['id' => 'partner-business', 'changes' => [[
            'field' => 'account_update',
            'value' => [
                'event' => 'PARTNER_REMOVED',
                'waba_info' => ['waba_id' => 'w1111', 'owner_business_id' => '42'],
                'disconnection_info' => ['reason' => 'PRIMARY_INACTIVITY', 'initiated_by' => 'SYSTEM'],
            ],
        ]]]]])->assertOk();

        $account->refresh();
        $this->assertSame(WaAccount::STATUS_DISCONNECTED, $account->status);
        $this->assertSame('PRIMARY_INACTIVITY', $account->disconnect_reason);
        $this->assertNotNull($account->disconnected_at);
        $this->assertStringContainsString('14 giorni', $account->last_error);
        $this->assertNull($tenant->activeAccount());

        Http::assertSent(fn ($request) => $request->url() === 'https://trattoria.test/api/private/wa/account'
            && $request['connected'] === false
            && $request['reason'] === 'PRIMARY_INACTIVITY');
        Mail::assertSent(\App\Mail\WaFailureAlertMail::class, 1);


        // Un secondo avviso uguale non manda nulla di nuovo.
        $this->signedWebhook(['entry' => [['id' => 'w1111', 'changes' => [[
            'field' => 'account_update',
            'value' => ['event' => 'PARTNER_REMOVED', 'waba_info' => ['waba_id' => 'w1111']],
        ]]]]])->assertOk();
        $this->assertSame(1, WaDelivery::where('endpoint', 'account')->count());
        Mail::assertSent(\App\Mail\WaFailureAlertMail::class, 1);
    }

    public function test_offboarded_then_reconnected_after_a_phone_change(): void
    {
        Http::fake(['*' => Http::response(['success' => true])]);
        [$tenant] = $this->tenant();
        $account = $this->account($tenant, '1111');

        $event = fn (string $name) => ['entry' => [['id' => 'w1111', 'time' => 1, 'changes' => [[
            'field' => 'account_update',
            'value' => ['event' => $name],
        ]]]]];

        $this->signedWebhook($event('ACCOUNT_OFFBOARDED'))->assertOk();
        $this->assertSame(WaAccount::STATUS_DISCONNECTED, $account->fresh()->status);

        $this->signedWebhook($event('ACCOUNT_RECONNECTED'))->assertOk();
        $this->assertSame(WaAccount::STATUS_ACTIVE, $account->fresh()->status);
        $this->assertNull($account->fresh()->disconnect_reason);

        $sent = WaDelivery::where('endpoint', 'account')->orderBy('id')->get()->map(fn ($d) => $d->payload['connected'])->all();
        $this->assertSame([false, true], $sent);
    }

    public function test_reconnected_does_not_revive_a_number_removed_by_partner_removed(): void
    {
        Http::fake(['*' => Http::response(['success' => true])]);
        [$tenant] = $this->tenant();
        $account = $this->account($tenant, '1111');

        foreach (['PARTNER_REMOVED', 'ACCOUNT_RECONNECTED'] as $name) {
            $this->signedWebhook(['entry' => [['id' => 'w1111', 'changes' => [[
                'field' => 'account_update', 'value' => ['event' => $name],
            ]]]]])->assertOk();
        }

        $this->assertSame(WaAccount::STATUS_DISCONNECTED, $account->fresh()->status);
    }

    public function test_account_api_reports_the_disconnection(): void
    {
        [$tenant, $key] = $this->tenant();
        $account = $this->account($tenant, '1111');
        $account->update(['status' => WaAccount::STATUS_DISCONNECTED, 'coexistence' => true, 'last_error' => 'Numero WhatsApp scollegato: prova.']);

        $this->withToken($key)->getJson('/api/v1/account')
            ->assertOk()
            ->assertJson(['connected' => false, 'status' => 'disconnected', 'coexistence' => true, 'last_error' => 'Numero WhatsApp scollegato: prova.']);
    }
}
