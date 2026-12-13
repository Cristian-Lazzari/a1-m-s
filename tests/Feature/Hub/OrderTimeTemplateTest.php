<?php

namespace Tests\Feature\Hub;

use App\Models\WaDelivery;
use App\Models\WaTemplate;
use App\Services\Whatsapp\OrderTimeTemplate;
use App\Services\Whatsapp\ReminderTemplate;
use Illuminate\Support\Facades\Http;

class OrderTimeTemplateTest extends HubTestCase
{
    public function test_texts_pass_the_same_checks_as_the_reminder(): void
    {
        foreach (OrderTimeTemplate::DEFAULTS as $language => $text) {
            $body = ReminderTemplate::normalize($text['body']);
            $this->assertSame(OrderTimeTemplate::PARAMS, ReminderTemplate::params($body), $language);

            foreach ($text['buttons'] as $label) {
                $this->assertLessThanOrEqual(ReminderTemplate::MAX_BUTTON, mb_strlen($label));
            }

            $definition = OrderTimeTemplate::definition($language);
            $this->assertSame('UTILITY', $definition['category']);
            $this->assertStringContainsString('{{4}}', $definition['components'][0]['text']);
            $this->assertCount(4, $definition['components'][0]['example']['body_text'][0]);
        }
    }

    public function test_nightly_sync_creates_it_where_missing_and_approval_does_not_touch_the_reminder(): void
    {
        [$tenant] = $this->tenant();
        $account = $this->account($tenant, '555');
        $reminder = WaTemplate::create([
            'wa_account_id' => $account->id,
            'name' => ReminderTemplate::BASE_NAME,
            'language' => 'it',
            'status' => WaTemplate::APPROVED,
            'body' => ReminderTemplate::DEFAULTS['it']['body'],
            'params' => [],
            'buttons' => ReminderTemplate::DEFAULTS['it']['buttons'],
            'current' => true,
        ]);

        Http::fake([
            'graph.facebook.com/*/w555/message_templates?*' => Http::response(['data' => []]),
            'graph.facebook.com/*/w555/message_templates' => Http::sequence()
                ->push(['id' => 'ot-it', 'status' => 'PENDING', 'category' => 'UTILITY'])
                ->push(['id' => 'ot-en', 'status' => 'PENDING', 'category' => 'UTILITY']),
            'trattoria.test/*' => Http::response(['ok' => true]),
        ]);

        $this->artisan('wa:sync-templates --all')->assertSuccessful();

        $created = $account->orderTimeTemplates()->orderBy('language')->get();
        $this->assertSame(['en', 'it'], $created->pluck('language')->all());
        $this->assertSame(['PENDING', 'PENDING'], $created->pluck('status')->all());
        $this->assertSame(OrderTimeTemplate::PARAMS, $created->first()->params);

        // Un secondo giro non lo ricrea.
        $this->artisan('wa:sync-templates --all')->assertSuccessful();
        $this->assertSame(2, $account->orderTimeTemplates()->count());
        Http::assertSentCount(6); // primo giro: 2 creazioni e 2 letture; secondo giro: solo le 2 letture

        $it = $created->firstWhere('language', 'it');
        $this->signedWebhook(['entry' => [['id' => 'w555', 'changes' => [[
            'field' => 'message_template_status_update',
            'value' => ['event' => 'APPROVED', 'message_template_id' => 'ot-it', 'message_template_name' => OrderTimeTemplate::BASE_NAME, 'message_template_language' => 'it'],
        ]]]]])->assertOk();

        $this->assertSame('APPROVED', $it->fresh()->status);
        $this->assertFalse((bool) $it->fresh()->current);
        $this->assertTrue($reminder->fresh()->current);
        $this->assertFalse(WaDelivery::where('endpoint', 'templates')->exists());
    }
}
