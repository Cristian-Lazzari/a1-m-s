<!doctype html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Collega WhatsApp · {{ $tenant->name }}</title>
    <style>
        :root { --bg: #f4f5f2; --card: #ffffff; --ink: #1d2320; --soft: #5d6862; --rule: #dfe3dc; --accent: #1f8a5b; --accent-ink: #ffffff; --warn: #b4441f; }
        @media (prefers-color-scheme: dark) {
            :root { --bg: #121614; --card: #1b201d; --ink: #e9ede9; --soft: #a3aea7; --rule: #2c332f; --accent: #3fb47f; --accent-ink: #0d1410; --warn: #f08a63; }
        }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; background: var(--bg); color: var(--ink); font: 16px/1.5 system-ui, -apple-system, "Segoe UI", sans-serif; display: grid; place-items: center; padding: 24px 16px; }
        main { width: 100%; max-width: 560px; background: var(--card); border: 1px solid var(--rule); border-radius: 16px; padding: 28px; }
        h1 { font-size: 1.4rem; margin: 0 0 4px; }
        .sub { color: var(--soft); margin: 0 0 20px; }
        ol { padding-left: 1.2rem; margin: 0 0 20px; }
        li { margin-bottom: 8px; }
        li ul { padding-left: 1.1rem; margin: 6px 0 0; color: var(--soft); }
        li li { margin-bottom: 4px; }
        .state { border: 1px solid var(--rule); border-radius: 12px; padding: 12px 14px; margin-bottom: 20px; }
        .state--error { border-color: var(--warn); color: var(--warn); }
        button, .btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; width: 100%; padding: 14px 18px; border: 0; border-radius: 12px; background: var(--accent); color: var(--accent-ink); font: inherit; font-weight: 600; cursor: pointer; text-decoration: none; }
        button[disabled] { opacity: .6; cursor: progress; }
        #result { margin-top: 18px; }
        .ok { color: var(--accent); font-weight: 600; }
        .err { color: var(--warn); }
        .back { margin-top: 12px; background: transparent; color: var(--ink); border: 1px solid var(--rule); }
    </style>
</head>
<body>
<main>
    <h1>Collega il WhatsApp di {{ $tenant->name }}</h1>
    <p class="sub">Da questo numero i clienti riceveranno il promemoria della prenotazione e potranno disdire con un tocco. Puoi usare il numero WhatsApp Business di sempre: continui a scrivere ai clienti dall'app come oggi.</p>

    @if ($account && $account->status === 'active')
        <div class="state">Numero già collegato: <strong>{{ $account->display_phone }}</strong>. Puoi ricollegarlo o collegarne un altro.</div>
    @elseif ($account && $account->status === 'disconnected')
        <div class="state state--error">{{ $account->last_error ?: 'Il numero è stato scollegato da WhatsApp.' }}</div>
    @elseif ($account && $account->status === 'error')
        <div class="state state--error">L'ultimo tentativo non è andato a buon fine: {{ $account->last_error }}</div>
    @endif

    <ol>
        <li>Tieni a portata di mano il telefono con il numero del locale.</li>
        <li><strong>Se il numero è già sull'app WhatsApp Business</strong> (versione 2.24.17 o successiva), lascialo lì: durante il collegamento ti verrà chiesto di confermare dall'app con un codice QR. Con questa scelta:
            <ul>
                <li>apri l'app WhatsApp Business almeno <strong>una volta ogni 14 giorni</strong>, altrimenti WhatsApp scollega il numero e i promemoria si fermano;</li>
                <li>dopo il collegamento i dispositivi collegati (computer, tablet) vanno ricollegati; WhatsApp per Windows non è supportato, usa WhatsApp Web dal browser;</li>
                <li>le liste broadcast restano in sola lettura e i messaggi effimeri non sono disponibili;</li>
                <li>i messaggi che scrivi tu dall'app restano gratuiti.</li>
            </ul>
        </li>
        <li><strong>Se usi un numero nuovo</strong> (va bene anche il fisso del locale), non deve essere attivo su nessuna app WhatsApp: arriverà un codice via SMS o con una chiamata.</li>
        <li>Accedi con Facebook, scegli o crea l'account aziendale del locale e inserisci il nome che i clienti vedranno.</li>
        <li>Alla fine aggiungi un metodo di pagamento in WhatsApp Manager: Meta addebita lì i promemoria (pochi centesimi l'uno).</li>
    </ol>

    @if (! $appId || ! $configId)
        <div class="state state--error">Collegamento non ancora configurato (META_APP_ID / META_ES_CONFIG_ID).</div>
    @else
        <button type="button" id="connect">Collega con Facebook</button>
    @endif

    <div id="result" role="status" aria-live="polite"></div>

    @if ($returnUrl)
        <a class="btn back" href="{{ $returnUrl }}">Torna al gestionale</a>
    @endif
</main>

@if ($appId && $configId)
<script>
    window.fbAsyncInit = function () {
        FB.init({ appId: @json($appId), autoLogAppEvents: true, xfbml: false, version: @json($graphVersion) });
    };

    // I dati del numero arrivano dal popup con un postMessage, il codice dal
    // callback di FB.login: si manda tutto al server quando ci sono entrambi.
    // businessApp: il numero resta nell'app WhatsApp Business (coexistence).
    const signup = { code: null, info: null, businessApp: false, sent: false };
    const result = document.getElementById('result');
    const button = document.getElementById('connect');

    const show = (html, cls) => { result.innerHTML = '<p class="' + (cls || '') + '">' + html + '</p>'; };
    const escape = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    window.addEventListener('message', (event) => {
        if (!event.origin.endsWith('facebook.com')) return;
        let data;
        try { data = JSON.parse(event.data); } catch (e) { return; }
        if (data.type !== 'WA_EMBEDDED_SIGNUP') return;

        // FINISH = numero nuovo; FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING = numero
        // già nell'app WhatsApp Business, che resta lì (coexistence).
        if (String(data.event).startsWith('FINISH')) {
            signup.info = data.data || {};
            signup.businessApp = data.event === 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING' || signup.info.is_on_biz_app === true;
            // Dalla v5 di Embedded Signup il WABA arriva in messaging_account_ids.
            if (!signup.info.waba_id && Array.isArray(signup.info.messaging_account_ids)) {
                signup.info.waba_id = signup.info.messaging_account_ids[0];
            }
            submit();
        } else if (data.event === 'CANCEL') {
            button.disabled = false;
            show('Collegamento interrotto' + (data.data && data.data.current_step ? ' (passaggio: ' + escape(data.data.current_step) + ')' : '') + '. Puoi riprovare quando vuoi.', 'err');
        } else if (data.event === 'ERROR') {
            button.disabled = false;
            show('Meta ha segnalato un errore: ' + escape(data.data && data.data.error_message), 'err');
        }
    });

    async function submit() {
        if (signup.sent || !signup.code || !signup.info) return;
        if (!signup.info.phone_number_id || !signup.info.waba_id) {
            show('Il popup si è chiuso senza un numero collegato. Riprova e completa tutti i passaggi.', 'err');
            button.disabled = false;
            return;
        }
        signup.sent = true;
        show(signup.businessApp
            ? 'Sto collegando il numero dell\'app WhatsApp Business e creando il messaggio di promemoria… Tieni aperta l\'app sul telefono.'
            : 'Sto attivando il numero e creando il messaggio di promemoria…');

        try {
            const response = await fetch(@json(route('whatsapp.connect.complete')), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
                body: JSON.stringify({
                    code: signup.code,
                    waba_id: signup.info.waba_id,
                    phone_number_id: signup.info.phone_number_id,
                    business_id: signup.info.business_id || null,
                    business_app: signup.businessApp,
                }),
            });
            const json = await response.json();

            if (json.ok) {
                show('✅ Numero <strong>' + escape(json.display_phone) + '</strong> collegato. Il messaggio di promemoria è in approvazione da Meta (di solito pochi minuti). Ricorda di aggiungere il metodo di pagamento in WhatsApp Manager, poi accendi i promemoria dal gestionale.'
                    + (json.coexistence ? '<br><br>Continui a usare l\'app WhatsApp Business come sempre: aprila almeno una volta ogni 14 giorni e ricollega i dispositivi collegati (computer, tablet).' : ''), 'ok');
            } else {
                show('Collegamento non completato: ' + escape(json.error || json.message), 'err');
                button.disabled = false;
                signup.sent = false;
            }
        } catch (e) {
            show('Collegamento non completato: il server non risponde. Riprova tra poco.', 'err');
            button.disabled = false;
            signup.sent = false;
        }
    }

    button.addEventListener('click', () => {
        button.disabled = true;
        signup.code = null; signup.info = null; signup.businessApp = false; signup.sent = false;
        result.innerHTML = '';

        FB.login((response) => {
            if (response.authResponse && response.authResponse.code) {
                signup.code = response.authResponse.code;
                submit();
            } else {
                button.disabled = false;
                if (!signup.info) show('Accesso a Facebook annullato.', 'err');
            }
        }, {
            config_id: @json($configId),
            response_type: 'code',
            override_default_response_type: true,
            // v4: prodotti e permessi stanno nella configurazione di Facebook Login
            // for Business (META_ES_CONFIG_ID). featureType abilita i numeri già
            // attivi sull'app WhatsApp Business (coexistence); sessionInfoVersion
            // in v4 è ignorato (sempre 3), lo si passa come negli esempi di Meta.
            extras: { setup: {}, featureType: 'whatsapp_business_app_onboarding', sessionInfoVersion: '3' },
        });
    });
</script>
<script async defer crossorigin="anonymous" src="https://connect.facebook.net/it_IT/sdk.js"></script>
@endif
</body>
</html>
