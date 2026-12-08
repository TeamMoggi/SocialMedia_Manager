<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Development log</title>
<link rel="icon" href="assets/moggies-international-icon.png">
<style>
:root{--bg:#f5f7fa;--surface:#fff;--text:#17212f;--muted:#566476;--line:#dbe2ea;--brand:#1b4c86;--brand-soft:#e7eff9}
@media (prefers-color-scheme:dark){:root{--bg:#0f1520;--surface:#172131;--text:#e5ebf2;--muted:#9daec2;--line:#2a3a50;--brand:#86b4ee;--brand-soft:#1b2b43}}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--text);font:15px/1.6 "Segoe UI",system-ui,Arial,sans-serif}
.wrap{max-width:900px;margin:0 auto;padding:24px 16px 56px}
header{display:flex;align-items:center;gap:14px;flex-wrap:wrap;background:var(--surface);border:1px solid var(--line);border-radius:14px;padding:16px 18px}
.plate{background:#fff;border:1px solid #e3e8ee;border-radius:12px;padding:7px 9px;display:flex}
.plate img{height:42px;width:auto;display:block}
.name{font-weight:700;font-size:18px}.name small{display:block;font-weight:400;font-size:13px;color:var(--muted)}
.meta{margin-left:auto;font-size:13px;color:var(--muted);text-align:right}
main h1{font-size:26px;margin:26px 0 6px}
main h2{font-size:20px;margin:30px 0 8px;padding-bottom:5px;border-bottom:2px solid var(--brand-soft)}
main h3{font-size:16px;margin:16px 0 6px}
a{color:var(--brand)}
hr{border:0;border-top:1px solid var(--line);margin:24px 0}
code,pre{font-family:Consolas,ui-monospace,monospace;font-size:13px}
code{background:var(--brand-soft);padding:1px 5px;border-radius:5px;word-break:break-word}
pre{background:var(--surface);border:1px solid var(--line);border-radius:10px;padding:10px 14px;overflow-x:auto}
pre code{background:none;padding:0}
table{border-collapse:collapse}td,th{border:1px solid var(--line);padding:4px 8px}
</style>
</head>
<body>
<div class="wrap">
<header>
  <div class="plate"><img src="assets/moggies-international-logo.png" alt="Moggies International logo"></div>
  <div class="name">Moggies International<small>SocialMedia Manager &middot; Development log</small></div>
  <div class="meta">Newest entry first<br><a href="guide">How to use</a></div>
</header>
<main>
{!! $body !!}
</main>
</div>
</body>
</html>
