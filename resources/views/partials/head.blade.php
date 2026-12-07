<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />

<title>{{ $title ?? config('app.name') }}</title>

{{-- Three faces, three jobs: headings, running text, and anything numeric.
     They arrive through @vite below, from this app's own build rather than a
     font CDN — see resources/css/fonts.css. Nothing to link here.
     See resources/css/tokens.css before adding a fourth. --}}

@vite(['resources/css/app.css', 'resources/js/app.js'])
@fluxAppearance
