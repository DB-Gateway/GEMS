<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="description" content="Gateway Property internal systems portal.">
<meta name="theme-color" content="#0B0F1A">
<title>{{ ($pageTitle ?? 'Gateway Property') === 'Gateway Property' ? 'Gateway Property' : 'Gateway Property | '.$pageTitle }}</title>
<link rel="icon" type="image/png" href="{{ asset('images/G-logo-no-bg.png') }}">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
@vite(['resources/css/app.css', 'resources/js/app.js'])
