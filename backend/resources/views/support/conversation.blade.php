<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow"><title>تواصل معنا | ركن</title>
    <style>body{background:#070a10;color:white;font:1rem system-ui;text-align:center}</style>
</head>
<body>
    <p id="status" role="status">جار فتح المحادثة</p>
    <script>
        window.chatwootSettings = {locale: 'ar', darkMode: 'dark'}
        window.addEventListener('chatwoot:ready', () => {
            document.getElementById('status').hidden = true
            window.$chatwoot.toggle('open')
        }, {once: true})
        function openConversation() {
            // Scope the verified student's session to this handoff even on a shared browser.
            const session = 'cw_conversation=' + encodeURIComponent({{ \Illuminate\Support\Js::from($conversationToken) }})
            document.cookie = session + '; Path=' + location.pathname + '; SameSite=Strict' + (location.protocol === 'https:' ? '; Secure' : '')
            if (!document.cookie.split('; ').includes(session)) return showRetry()
            window.chatwootSDK.run({
                websiteToken: {{ \Illuminate\Support\Js::from(config('services.chatwoot.website_token')) }},
                baseUrl: {{ \Illuminate\Support\Js::from(rtrim(config('services.chatwoot.url'), '/')) }},
            })
        }
        function showRetry() {
            document.getElementById('status').textContent = 'تعذّر فتح المحادثة'
            document.getElementById('retry').hidden = false
        }
        window.addEventListener('pageshow', event => { if (event.persisted) location.reload() })
    </script>
    <button id="retry" hidden onclick="location.reload()">إعادة المحاولة</button>
    <script src="{{ rtrim(config('services.chatwoot.url'), '/') }}/packs/js/sdk.js" onload="openConversation()" onerror="showRetry()"></script>
</body>
</html>
