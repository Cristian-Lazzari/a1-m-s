<?php

namespace Tests\Feature\Hub;

use App\Models\WaAccount;
use App\Models\WaDelivery;
use App\Models\WaTemplate;
use App\Services\Whatsapp\MarketingTemplate;
use App\Services\Whatsapp\ReminderTemplate;
use Illuminate\Support\Facades\Http;

class MarketingTemplateTest extends HubTestCase
{
    public function test_validation_catches_what_meta_would_reject(): void
    {
        $errors = fn (string $body, ?string $link = null, ?string $url = null, string $stop = 'Stop promozioni') => implode(' | ', MarketingTemplate::validate($body, $link, $url, $stop));

        $this->assertSame('', $errors('Ciao {nome}, giovedì serata jazz da noi!', 'Prenota', 'https://db.x.it/api/marketing/click/'));
        $this->assertStringContainsString('{ora}', $errors('Ciao {nome}, alle {ora} si parte.'));
        $this->assertStringContainsString('iniziare con una variabile', $errors('{nome}, giovedì jazz.'));
        $this->assertStringContainsString('finire con una variabile', $errors('Giovedì jazz, ti aspettiamo {nome}'));
        $this->assertStringContainsString('https', $errors('Ciao, giovedì jazz.', 'Prenota', 'http://db.x.it/'));
        $this->assertStringContainsString('troppo lungo', $errors('Ciao, giovedì jazz.', null, null, str_repeat('x', 26)));
    }

    public function test_definition_has_photo_link_with_customer_token_and_stop_button(): void
    {
        $definition = MarketingTemplate::definition('promo_jazz_it_1', 'it', 'Ciao {nome}, giovedì jazz!', 'H123', 'Prenota', 'https://db.x.it/api/marketing/click/', 'Stop promozioni');

        $this->assertSame('MARKETING', $definition['category']);
        $this->assertSame(['type' => 'HEADER', 'format' => 'IMAGE', 'example' => ['header_handle' => ['H123']]], $definition['components'][0]);
        $this->assertSame('Ciao {{1}}, giovedì jazz!', $definition['components'][1]['text']);
        $this->assertSame([['Luca']], $definition['components'][1]['example']['body_text']);
        $this->assertSame('https://db.x.it/api/marketing/click/{{1}}', $definition['components'][2]['buttons'][0]['url']);
        $this->assertSame(['type' => 'QUICK_REPLY', 'text' => 'Stop promozioni'], $definition['components'][2]['buttons'][1]);
    }

    public function test_a_restaurant_proposes_a_message_with_photo_and_it_stays_apart_from_the_reminder(): void
    {
        [$tenant, $key] = $this->tenant();
        $account = $this->account($tenant, '777');

        Http::fake([
            'trattoria.test/storage/*' => Http::response('jpegbytes', 200, ['Content-Type' => 'image/jpeg']),
            'graph.facebook.com/*/app-id/uploads*' => Http::response(['id' => 'upload:abc']),
            'graph.facebook.com/*/upload:abc' => Http::response(['h' => 'HANDLE-1']),
            'graph.facebook.com/*/w777/message_templates' => Http::response(['id' => 'm-1', 'status' => 'PENDING', 'category' => 'MARKETING']),
        ]);

        $this->withToken($key)->postJson('/api/v1/marketing-templates', [
            'title' => 'Serata Jazz!',
            'language' => 'it',
            'body' => 'Ciao {nome}, giovedì serata jazz con aperitivo.',
            'image_url' => 'https://trattoria.test/storage/promo.jpg',
            'link_text' => 'Prenota',
            'link_url' => 'https://trattoria.test/api/marketing/click/',
        ])->assertOk()
            ->assertJsonPath('template.name', 'promo_serata_jazz_it_1')
            ->assertJsonPath('template.kind', 'marketing')
            ->assertJsonPath('template.header.type', 'IMAGE')
            ->assertJsonPath('template.buttons.1.text', 'Stop promozioni');

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/upload:abc') && $r->header('Authorization')[0] === 'OAuth restaurant-token-777' && $r->body() === 'jpegbytes');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/w777/message_templates')
            && $r['category'] === 'MARKETING'
            && $r['components'][0]['example']['header_handle'] === ['HANDLE-1']);

        $this->assertSame(1, $account->marketingTemplates()->count());
        $this->assertSame(0, $account->templates()->count());

        // Il promemoria non li vede.
        $this->withToken($key)->getJson('/api/v1/templates')->assertJsonCount(0, 'templates');
        $this->withToken($key)->getJson('/api/v1/marketing-templates')->assertJsonCount(1, 'templates');
    }

    public function test_two_configurable_buttons_replace_the_stop_button(): void
    {
        [$tenant, $key] = $this->tenant();
        $this->account($tenant, '776');
        Http::fake(['graph.facebook.com/*/w776/message_templates' => Http::response(['id' => 'm-2', 'status' => 'PENDING'])]);
        $send = fn (array $buttons) => $this->withToken($key)->postJson('/api/v1/marketing-templates', [
            'title' => 'Jazz', 'language' => 'it', 'body' => 'Ciao, giovedì jazz.', 'buttons' => $buttons,
        ]);
        $button = fn (string $text, int $n) => ['text' => $text, 'url' => "https://trattoria.test/api/marketing/wa/{$n}/"];

        $send([$button('Ordina', 1), $button('ordina ', 2)])->assertStatus(422)->assertJsonPath('errors.0', 'I due pulsanti devono avere un testo diverso.');
        $send([$button('A', 1), $button('B', 2), $button('C', 3)])->assertStatus(422);
        Http::assertNothingSent();

        $send([$button('Ordina ora', 1), $button('Prenota ora', 2)])->assertOk()->assertJsonCount(2, 'template.buttons')->assertJsonPath('template.buttons.1.type', 'URL');
        Http::assertSent(fn ($r) => collect($r['components'])->firstWhere('type', 'BUTTONS')['buttons'] === [
            ['type' => 'URL', 'text' => 'Ordina ora', 'url' => 'https://trattoria.test/api/marketing/wa/1/{{1}}', 'example' => ['https://trattoria.test/api/marketing/wa/1/esempio']],
            ['type' => 'URL', 'text' => 'Prenota ora', 'url' => 'https://trattoria.test/api/marketing/wa/2/{{1}}', 'example' => ['https://trattoria.test/api/marketing/wa/2/esempio']],
        ]);

        // Senza pulsanti il messaggio è solo testo.
        $send([])->assertOk()->assertJsonCount(0, 'template.buttons');
        Http::assertSent(fn ($r) => collect($r['components'])->pluck('type')->all() === ['BODY']);
    }

    public function test_invalid_text_never_reaches_meta(): void
    {
        [$tenant, $key] = $this->tenant();
        $this->account($tenant, '778');
        Http::fake();

        $this->withToken($key)->postJson('/api/v1/marketing-templates', [
            'title' => 'x', 'language' => 'it', 'body' => '{nome} vieni giovedì',
        ])->assertStatus(422)->assertJsonPath('ok', false);

        Http::assertNothingSent();
    }

    public function test_approval_goes_to_the_marketing_endpoint_and_leaves_the_reminder_alone(): void
    {
        [$tenant] = $this->tenant();
        $account = $this->account($tenant, '779');
        $reminder = WaTemplate::create([
            'wa_account_id' => $account->id, 'name' => ReminderTemplate::BASE_NAME, 'language' => 'it',
            'status' => WaTemplate::APPROVED, 'body' => 'x', 'params' => [], 'buttons' => ['a', 'b'], 'current' => true,
        ]);
        $promo = WaTemplate::create([
            'wa_account_id' => $account->id, 'kind' => WaTemplate::KIND_MARKETING, 'name' => 'promo_jazz_it_1', 'language' => 'it',
            'meta_id' => 'm-9', 'status' => WaTemplate::PENDING, 'body' => 'Ciao, jazz.', 'params' => [],
            'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Stop promozioni']],
        ]);

        Http::fake(['trattoria.test/*' => Http::response(['ok' => true])]);

        $this->signedWebhook(['entry' => [['id' => 'w779', 'changes' => [[
            'field' => 'message_template_status_update',
            'value' => ['event' => 'APPROVED', 'message_template_id' => 'm-9', 'message_template_name' => 'promo_jazz_it_1', 'message_template_language' => 'it'],
        ]]]]])->assertOk();

        $this->assertSame(WaTemplate::APPROVED, $promo->fresh()->status);
        $this->assertFalse($promo->fresh()->current);
        $this->assertTrue($reminder->fresh()->current);

        $delivery = WaDelivery::latest('id')->first();
        $this->assertSame('marketing-templates', $delivery->endpoint);
        $this->assertSame('promo_jazz_it_1', $delivery->payload['templates'][0]['name']);
    }

    public function test_rejection_explains_why_in_marketing_terms(): void
    {
        [$tenant] = $this->tenant();
        $account = $this->account($tenant, '780');
        $promo = WaTemplate::create([
            'wa_account_id' => $account->id, 'kind' => WaTemplate::KIND_MARKETING, 'name' => 'promo_x_it_1', 'language' => 'it',
            'meta_id' => 'm-10', 'status' => WaTemplate::PENDING, 'body' => 'Ciao.', 'params' => [], 'buttons' => [],
        ]);
        Http::fake(['trattoria.test/*' => Http::response(['ok' => true])]);

        $this->signedWebhook(['entry' => [['id' => 'w780', 'changes' => [[
            'field' => 'message_template_status_update',
            'value' => ['event' => 'REJECTED', 'reason' => 'SCAM', 'message_template_id' => 'm-10', 'message_template_name' => 'promo_x_it_1', 'message_template_language' => 'it'],
        ]]]]])->assertOk();

        $this->assertStringContainsString('ingannevole', $promo->fresh()->reason);
    }

    public function test_a_message_can_be_deleted(): void
    {
        [$tenant, $key] = $this->tenant();
        $account = $this->account($tenant, '781');
        WaTemplate::create([
            'wa_account_id' => $account->id, 'kind' => WaTemplate::KIND_MARKETING, 'name' => 'promo_x_it_1', 'language' => 'it',
            'meta_id' => 'm-11', 'status' => WaTemplate::APPROVED, 'body' => 'Ciao.', 'params' => [], 'buttons' => [],
        ]);
        Http::fake(['graph.facebook.com/*' => Http::response(['success' => true])]);

        $this->withToken($key)->deleteJson('/api/v1/marketing-templates/promo_x_it_1')->assertOk()->assertJsonCount(0, 'templates');
        $this->withToken($key)->deleteJson('/api/v1/marketing-templates/promo_x_it_1')->assertNotFound();
        $this->assertSame(0, $account->marketingTemplates()->count());
    }
}
