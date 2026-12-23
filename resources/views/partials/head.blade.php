<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<meta name="robots" content="noindex, nofollow">
<meta name="color-scheme" content="light dark">

<title>
    {{ filled($title ?? null) ? $title.($titleSeparator ?? ' - ').($brandName ?? config('app.name', 'Laravel')) : ($brandName ?? config('app.name', 'Laravel')) }}
</title>

{{-- Cloudflare edges these for hours regardless of origin headers, and
browsers cache favicons especially aggressively; bump this version
whenever any of the three files below changes so it's actually visible
instead of waiting out a cache. --}}
<link rel="icon" href="/favicon.ico?v=2" sizes="any">
<link rel="icon" href="/favicon.svg?v=2" type="image/svg+xml">
<link rel="apple-touch-icon" href="/apple-touch-icon.png?v=2">

@fonts

@vite(['resources/css/app.css', 'resources/js/app.js'])
@fluxAppearance
