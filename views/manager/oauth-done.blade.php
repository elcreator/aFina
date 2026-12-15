{{--
    The end of a connect, in the window the Connect button opened: a page of its own, never the module page, which
    would stand here without the manager around it. It tells the module page that started the connect and closes
    once that page answers. The two meet on a BroadcastChannel, since a provider's Cross-Origin-Opener-Policy may cut
    window.opener. Without an answer it stays, with the result and a link that opens the module inside the manager.

    View data: $ui (Ui), $outcome (?string, one of ConnectionAdmin::OAUTH_OUTCOMES), $failure (?AdminFailure),
    $connection (?string), $back (the link).
--}}
<!DOCTYPE html>
<html lang="{{ $ui->locale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="same-origin">
    <meta name="robots" content="noindex">
    <title>{{ $ui->t('module_name') }}</title>
    @include('aFina::manager.partials.styles')
</head>
<body>
<div class="af-shell" id="af-oauth-done" data-connection="{{ $connection }}" data-outcome="{{ $outcome }}">
    @if($failure)
        @php($problem = $ui->failure($failure))
        <div class="af-alert af-error" role="alert"><strong>{{ $problem['title'] }}</strong> {{ $problem['detail'] }}</div>
    @else
        <div class="af-alert {{ $outcome === 'connected' ? 'af-ok' : 'af-error' }}" role="status">{{ $ui->t($outcome === 'connected' ? 'ui_oauth_done_connected' : 'oauth_outcome_' . $outcome) }}</div>
    @endif
    <p><a class="af-btn" href="{{ $back }}">{{ $ui->t('ui_oauth_done_back') }}</a></p>
    <p class="af-note">{{ $ui->t('ui_oauth_done_close') }}</p>
</div>
@if(!$failure)
    <script>
        if (window.BroadcastChannel) {
            var channel = new BroadcastChannel('afina-oauth');
            var done = document.getElementById('af-oauth-done').dataset;
            channel.onmessage = function (e) {
                if (e.data && e.data.seen === done.connection) window.close();
            };
            channel.postMessage({connection: done.connection, outcome: done.outcome});
        }
    </script>
@endif
</body>
</html>
