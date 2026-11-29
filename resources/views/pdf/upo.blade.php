<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<title>{{ __('Confirmation of receipt (UPO)') }}</title>
<style>
    @page { margin: 34px 40px 50px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.5px; color: #1f2937; }
    h1 { font-size: 17px; margin: 0 0 4px; color: #0a7d65; }
    .muted { color: #6b7280; }
    table { border-collapse: collapse; width: 100%; }
    td, th { padding: 6px 8px; border-bottom: 1px solid #e5e7eb; vertical-align: top; text-align: left; }
    th { width: 32%; font-weight: normal; color: #6b7280; }
    .doc { margin-top: 16px; border: 1px solid #d1d5db; }
    .doc h2 { font-size: 11px; margin: 0; padding: 7px 8px; background: #f3f4f6; }
    code { font-family: 'DejaVu Sans Mono', monospace; font-size: 8.5px; word-break: break-all; }
    .foot { position: fixed; bottom: -30px; left: 0; right: 0; font-size: 8px; color: #9ca3af; text-align: center; }
</style>
</head>
<body>
<h1>{{ __('Confirmation of receipt (UPO)') }}</h1>
<div class="muted">{{ __('Issued by the National e-Invoice System (KSeF). The XML file with the Ministry\'s signature is the official document; this is a readable copy.') }}</div>

<table style="margin-top: 14px">
    <tr><th>{{ __('Received by') }}</th><td>{{ $upo['receiver'] }}</td></tr>
    <tr><th>{{ __('Session') }}</th><td><code>{{ $upo['session'] }}</code></td></tr>
    <tr><th>{{ __('Taxpayer (NIP)') }}</th><td>{{ $upo['context_nip'] }}</td></tr>
    <tr><th>{{ __('Form') }}</th><td>{{ $upo['form'] }} &mdash; {{ $upo['schema'] }}</td></tr>
</table>

@foreach ($upo['documents'] as $doc)
    <div class="doc">
        <h2>{{ __('Document') }} {{ $doc['number'] }}</h2>
        <table>
            <tr><th>{{ __('KSeF number') }}</th><td><code>{{ $doc['ksef_number'] }}</code></td></tr>
            <tr><th>{{ __('Seller (NIP)') }}</th><td>{{ $doc['seller_nip'] }}</td></tr>
            <tr><th>{{ __('Issue date') }}</th><td>{{ $doc['issued'] }}</td></tr>
            <tr><th>{{ __('Sent') }}</th><td>{{ $doc['sent_at'] }}</td></tr>
            <tr><th>{{ __('KSeF number given') }}</th><td>{{ $doc['numbered_at'] }}</td></tr>
            <tr><th>{{ __('Way of sending') }}</th><td>{{ $doc['mode'] }}</td></tr>
            <tr><th>{{ __('Document hash (SHA-256)') }}</th><td><code>{{ $doc['hash'] }}</code></td></tr>
        </table>
    </div>
@endforeach

<div class="foot">{{ __('Readable copy of the UPO') }} &middot; {{ $upo['documents'][0]['ksef_number'] }}</div>
</body>
</html>
