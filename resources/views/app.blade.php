<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @vite(['resources/css/app.css', 'resources/js/app.tsx'])
    <title inertia>KSeF App</title>
    @inertiaHead
</head>
<body>
    @inertia
</body>
</html>
