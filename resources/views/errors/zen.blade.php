{{--
    Frame of every error page (403, 404, 419, 429, 500, 503). Plain HTML and
    inline CSS on purpose: it must still render when the database, the
    session or the built assets are what broke.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>@yield('title') - {{ config('app.name', 'Zenister') }}</title>
<link rel="icon" href="/favicon.ico" sizes="any">
<link rel="icon" href="/favicon-96.png" type="image/png" sizes="96x96">
<style>
*,*::before,*::after{box-sizing:border-box}
html{background:#0d0e12;color-scheme:dark}
body{margin:0;min-height:100vh;min-height:100svh;display:flex;flex-direction:column;color:#f5f5f7;font-family:Geist,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif;font-size:16px;line-height:1.5;-webkit-font-smoothing:antialiased;overflow-x:hidden;position:relative}
.glow{position:fixed;inset:-8%;z-index:0;pointer-events:none;background:radial-gradient(520px 380px at 22% -4%,rgb(255 122 69 / .34),transparent 70%),radial-gradient(560px 420px at 78% 2%,rgb(255 77 157 / .26),transparent 70%),radial-gradient(620px 460px at 58% 34%,rgb(160 125 255 / .16),transparent 72%)}
header,main{position:relative;z-index:1;width:100%;max-width:1120px;margin:0 auto;padding:0 16px}
header{padding-top:20px}
.brand{display:inline-flex;align-items:center;gap:10px;color:inherit;text-decoration:none;border-radius:12px}
.brand img{width:32px;height:32px;flex:none}
.brand span{font-family:Geist,ui-sans-serif,system-ui,sans-serif;font-weight:800;font-size:1.35rem;letter-spacing:-.035em;line-height:1}
main{flex:1;display:flex;flex-direction:column;justify-content:center;gap:20px;padding-top:48px;padding-bottom:72px}
.code{margin:0;font-family:"Geist Mono",ui-monospace,Consolas,monospace;font-size:.875rem;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:#ff7a45}
h1{margin:0;max-width:16ch;font-family:Geist,ui-sans-serif,system-ui,sans-serif;font-weight:800;font-size:clamp(2.6rem,9vw,5.5rem);line-height:.95;letter-spacing:-.04em;text-wrap:balance}
h1 em{font-style:normal;background:linear-gradient(100deg,#ffb347,#ff7a45 35%,#ff4d9d 70%,#a07dff);-webkit-background-clip:text;background-clip:text;color:transparent}
p.lead{margin:0;max-width:46ch;font-size:1.125rem;color:#9b9da8;text-wrap:pretty}
.actions{display:flex;flex-wrap:wrap;gap:12px;margin-top:8px}
.pill{display:inline-flex;align-items:center;justify-content:center;height:48px;padding:0 24px;border-radius:999px;font:inherit;font-weight:600;text-decoration:none;cursor:pointer;border:1px solid rgb(255 255 255 / .15);background:rgb(22 23 28 / .8);color:#f5f5f7;transition:transform .15s ease}
.pill.primary{border-color:transparent;background:#ff7a45;color:#1b0d06}
.pill:hover{transform:scale(1.03)}
.pill:active{transform:scale(.97)}
a:focus-visible,button:focus-visible{outline:2px solid #f5f5f7;outline-offset:3px}
@media (min-width:640px){header,main{padding-left:24px;padding-right:24px}header{padding-top:28px}}
@media (prefers-reduced-motion:reduce){.pill{transition:none}.pill:hover,.pill:active{transform:none}}
</style>
</head>
<body>
<div class="glow" aria-hidden="true"></div>
<header>
<a class="brand" href="/" aria-label="{{ config('app.name', 'Zenister') }} home">
<img src="/logo.webp" alt="" aria-hidden="true" width="128" height="128">
<span>{{ config('app.name', 'Zenister') }}</span>
</a>
</header>
<main>
<p class="code">Error @yield('code')</p>
<h1>@yield('headline')</h1>
<p class="lead">@yield('message')</p>
<div class="actions">
@hasSection('actions')
@yield('actions')
@else
<a class="pill primary" href="/">Back to home</a>
<button class="pill" type="button" id="error-back">Go back</button>
@endif
</div>
{{-- The page's Content-Security-Policy only runs script that carries its nonce: no inline handlers. --}}
<script nonce="{{ Illuminate\Support\Facades\Vite::cspNonce() }}">
    document.getElementById('error-back')?.addEventListener('click', function () { history.back(); });
</script>
</main>
</body>
</html>
