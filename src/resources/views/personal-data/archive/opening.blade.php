<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<meta charset="utf-8">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<meta name="color-scheme" content="light dark">
<title>{{ __('personal_data.archive.title', ['site' => $site]) }}</title>
<style>
:root { color-scheme: light dark; --page: #fafaf9; --card: #ffffff; --text: #1c1917; --soft: #57534e; --line: #d6d3d1; --link: #1d4ed8; --note: #fef3c7; }
@media (prefers-color-scheme: dark) { :root { --page: #181818; --card: #282624; --text: #f5f5f4; --soft: #c5bfba; --line: #4a4643; --link: #93c5fd; --note: #422c0a; } }
* { box-sizing: border-box; }
body { margin: 0; background: var(--page); color: var(--text); font: 1rem/1.6 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
header, nav, main { max-width: 52rem; margin: 0 auto; padding: 1.5rem 1.25rem 0; }
main { padding-bottom: 3rem; }
h1 { margin: 0 0 .5rem; font-size: 1.75rem; line-height: 1.25; }
h2 { margin: 0 0 .5rem; font-size: 1.25rem; line-height: 1.3; }
h3 { margin: 1.25rem 0 .25rem; font-size: 1rem; overflow-wrap: anywhere; }
p { margin: .5rem 0; }
a { color: var(--link); }
a:focus-visible { outline: 3px solid var(--link); outline-offset: 2px; }
.soft { color: var(--soft); }
.note { margin: .75rem 0; padding: .75rem 1rem; border: 1px solid var(--line); border-radius: .5rem; background: var(--note); }
nav ul { margin: .5rem 0 0; padding-left: 1.25rem; }
nav li { overflow-wrap: anywhere; }
section { margin-top: 1.5rem; padding: 1.25rem; border: 1px solid var(--line); border-radius: .5rem; background: var(--card); }
section h2, section li { overflow-wrap: anywhere; }
section ul { margin: .5rem 0; padding-left: 1.25rem; }
dl { display: grid; grid-template-columns: minmax(8rem, 14rem) minmax(0, 1fr); gap: .25rem 1rem; margin: 0; padding: .5rem 0 1rem; border-bottom: 1px solid var(--line); }
dt { color: var(--soft); overflow-wrap: anywhere; }
dd { margin: 0; white-space: pre-wrap; overflow-wrap: anywhere; }
dd.files { white-space: normal; }
dd.files ul { margin: 0; }
@media (max-width: 36rem) { dl { grid-template-columns: minmax(0, 1fr); gap: 0; } dd { margin-bottom: .5rem; } }
@media print { body { background: none; } section { border: 0; padding: 0; } nav { display: none; } }
</style>
</head>
<body>
<header>
<h1>{{ __('personal_data.archive.heading') }}</h1>
<p>{{ __('personal_data.archive.intro', ['site' => $site, 'when' => $when]) }}</p>
<p class="soft">{{ __('personal_data.archive.files') }}</p>
@if ($files > 0)
<p class="soft">{{ __('personal_data.archive.attached') }}</p>
@endif
<p class="soft">{{ __('personal_data.archive.keep_safe') }}</p>
@if ($filesLeftOut > 0)
<div class="note">
<h2>{{ __('personal_data.archive.left_out') }}</h2>
<p>{{ trans_choice('personal_data.archive.left_out_intro', $filesLeftOut) }}</p>
</div>
@endif
@if ($missing !== [])
<div class="note">
<h2>{{ __('personal_data.archive.missing') }}</h2>
<p>{{ __('personal_data.archive.missing_intro') }}</p>
<ul>
@foreach ($missing as $module)
<li>{{ $module }}</li>
@endforeach
</ul>
<p>{{ __('personal_data.archive.missing_help') }}</p>
</div>
@endif
@if ($undeclared !== [])
<div class="note">
<h2>{{ __('personal_data.archive.undeclared') }}</h2>
<p>{{ __('personal_data.archive.undeclared_intro') }}</p>
<ul>
@foreach ($undeclared as $module)
<li>{{ $module }}</li>
@endforeach
</ul>
<p>{{ __('personal_data.archive.undeclared_help') }}</p>
</div>
@endif
</header>
<nav aria-labelledby="indice">
<h2 id="indice">{{ __('personal_data.archive.contents') }}</h2>
<ul>
@foreach ($sources as $source)
<li><a href="#{{ $source['anchor'] }}">{{ $source['label'] }}</a></li>
@endforeach
</ul>
</nav>
<main>
