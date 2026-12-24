<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\WaAccount;
use App\Services\Whatsapp\MarketingTemplate;
use App\Services\Whatsapp\MarketingTemplateManager;
use App\Services\Whatsapp\MetaGraphException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * I messaggi promozionali del ristorante, per campagne e automazioni.
 * Si mandano con POST /api/v1/messages (channel "restaurant", solo "fallback").
 */
class MarketingTemplateController extends Controller
{
    /** GET /api/v1/marketing-templates[?refresh=1] */
    public function index(Request $request, MarketingTemplateManager $templates): JsonResponse
    {
        $account = $this->account($request);

        if ($account && $request->boolean('refresh')) {
            try {
                $templates->sync($account);
            } catch (MetaGraphException $e) {
                // Si mostrano gli stati che l'hub conosce già.
            }
        }

        return response()->json([
            'connected' => $account !== null,
            'templates' => $account ? $templates->payload($account) : [],
            'variables' => MarketingTemplate::VARIABLES,
            'default_stop' => MarketingTemplate::DEFAULT_STOP,
            'limits' => ['body' => MarketingTemplate::MAX_BODY, 'button' => MarketingTemplate::MAX_BUTTON],
        ]);
    }

    /**
     * POST /api/v1/marketing-templates
     * { "title": "Serata jazz", "language": "it", "body": "Ciao {nome}, ...",
     *   "image_url": "https://.../foto.jpg",
     *   "buttons": [{ "text": "Scopri", "url": "https://db.x/api/marketing/wa/1/" }] }   (da 0 a 2 pulsanti)
     * I gestionali non aggiornati mandano link_text, link_url e stop_text al posto di buttons.
     */
    public function store(Request $request, MarketingTemplateManager $templates): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'language' => ['required', Rule::in(MarketingTemplate::LANGUAGES)],
            'body' => ['required', 'string', 'max:2000'],
            'image_url' => ['nullable', 'string', 'max:2000'],
            'link_text' => ['nullable', 'string', 'max:100'],
            'link_url' => ['nullable', 'string', 'max:2000'],
            'stop_text' => ['nullable', 'string', 'max:100'],
            'buttons' => ['sometimes', 'array', 'max:' . MarketingTemplate::MAX_LINKS],
            'buttons.*.text' => ['required', 'string', 'max:100'],
            'buttons.*.url' => ['required', 'string', 'max:2000'],
        ]);

        $account = $this->account($request);

        if (! $account) {
            return response()->json(['ok' => false, 'errors' => ['Il numero WhatsApp del locale non è collegato.']], 409);
        }

        $result = $templates->propose(
            $account,
            $data['title'],
            $data['language'],
            $data['body'],
            $data['image_url'] ?? null,
            $data['link_text'] ?? null,
            $data['link_url'] ?? null,
            $data['stop_text'] ?? null,
            $request->has('buttons') ? array_values($data['buttons'] ?? []) : null,
        );

        return response()->json([
            'ok' => $result['ok'],
            'errors' => $result['errors'],
            'template' => $result['template']?->toTenantArray(),
            'templates' => $templates->payload($account),
        ], $result['ok'] ? 200 : 422);
    }

    /** DELETE /api/v1/marketing-templates/{name} */
    public function destroy(Request $request, string $name, MarketingTemplateManager $templates): JsonResponse
    {
        $account = $this->account($request);

        if (! $account || ! $templates->delete($account, $name)) {
            return response()->json(['ok' => false], 404);
        }

        return response()->json(['ok' => true, 'templates' => $templates->payload($account)]);
    }

    private function account(Request $request): ?WaAccount
    {
        return $request->attributes->get('tenant')->accounts()->where('status', WaAccount::STATUS_ACTIVE)->latest('id')->first();
    }
}
