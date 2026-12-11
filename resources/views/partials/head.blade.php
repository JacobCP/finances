<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<meta name="color-scheme" content="light dark" />

<title>{{ $title ?? config('app.name') }}</title>

{{-- Two faces: Geist Sans for words, Geist Mono for figures and keys. They
     arrive through @vite below, from this app's own build rather than a font
     CDN — see resources/css/fonts.css. Light or dark follows the device:
     @fluxAppearance sets .dark on <html>, which tokens.css reads. --}}

@vite(['resources/css/app.css', 'resources/js/app.js'])
@fluxAppearance
