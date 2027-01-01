{{--
    The aFina module page, rendered into the manager's main frame by a routing module, so it owns
    the whole document. On Evolution 3.6+ with evo-ui it lives in evo-ui's shell and theme; on 3.5
    it is a standalone page with its own plain styles. Server-rendered, no script but the copy button
    of the OAuth redirect URI, the Connect window and the E-mail tab's editor: reads are links and GET forms, every change is a POST form carrying the
    session's CSRF token.

    View data: $ui (Ui), $tab, $filters, $data, $badges (tab => count), $canManage, $notice, $count, $note (?array: a package's own words after a change), $failure (?AdminFailure),
    $old (the fields of a refused change), $issuerProblems (why new orders get no invoice, by environment),
    $theme (?array), $oauth (connections tab: the OAuth callback URL, whether it is local, the outcome to explain),
    $packageTabs (PackageTab list this manager may see), $package (?PackageTab shown) and $packageHtml (its HTML, escaped by its package).
--}}
<!DOCTYPE html>
@if($theme)
<html lang="{{ $ui->locale() }}" class="evo-ui-page {{ $theme['classes'] }}" data-theme="{{ $theme['theme'] }}" data-theme-mode="{{ $theme['mode'] }}">
@else
<html lang="{{ $ui->locale() }}">
@endif
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="same-origin">
    <title>{{ $ui->t('module_name') }} · {{ $package ? $ui->label($package->label) : $ui->t('tab_' . $tab) }}</title>
    @if($theme)
        @include('evo::partials.assets')
    @endif
    @include('aFina::manager.partials.styles')
</head>
@if($theme)
<body class="evo-ui-page {{ $theme['classes'] }}" data-theme="{{ $theme['theme'] }}" data-theme-mode="{{ $theme['mode'] }}">
<div class="evo-ui af-evo {{ $theme['classes'] }}" data-evo-ui-root data-theme="{{ $theme['theme'] }}" data-theme-mode="{{ $theme['mode'] }}">
@else
<body>
<div>
@endif
<div class="af-shell">
    <header class="af-head">
        <h1>{{ $ui->t('module_name') }}</h1>
        <p class="af-muted">{{ $ui->t('module_description') }}</p>
    </header>

    <nav class="af-tabs" aria-label="{{ $ui->t('module_name') }}">
        @foreach(\Elcreator\aFina\Manager\ModuleController::TABS as $name)
            <a class="af-tab" href="{{ $ui->url(['tab' => $name]) }}" @if($name === $tab) aria-current="page" @endif>{{ $ui->t('tab_' . $name) }}@if($badges[$name] ?? 0) <span class="af-badge is-bad" title="{{ $badges[$name] === '?' ? $ui->t('ui_tab_badge_unknown') : $ui->t('ui_tab_badge_' . $name, ['n' => $badges[$name]]) }}">{{ $badges[$name] }}</span>@endif</a>
        @endforeach
        @foreach($packageTabs ?? [] as $extra)
            <a class="af-tab" href="{{ $ui->url(['tab' => $extra->key]) }}" @if($extra->key === $tab) aria-current="page" @endif>{{ $ui->label($extra->label) }}</a>
        @endforeach
    </nav>

    @if($notice)
        <div class="af-alert af-ok" role="status">{{ $ui->t('notice_' . $notice, ['n' => $count ?? 0]) }}</div>
    @endif
    @isset($note)
        <div class="af-alert {{ ['success' => 'af-ok', 'warning' => 'af-warn'][$note['level']] ?? 'af-info' }}" role="{{ $note['level'] === 'warning' ? 'alert' : 'status' }}">{{ $ui->label($note['text']) }}@isset($note['link']) <a href="{{ $ui->moduleUrl . $note['link']['url'] }}">{{ $ui->label($note['link']['label']) }}</a>@endisset</div>
    @endisset
    @if($failure)
        @php($problem = $ui->failure($failure))
        <div class="af-alert af-error" role="alert"><strong>{{ $problem['title'] }}</strong> {{ $problem['detail'] }}</div>
    @endif
    @if(!$canManage)
        <p class="af-note">{{ $ui->t('ui_read_only') }}</p>
    @endif

    <main>
        @if($package ?? null)
            {!! $packageHtml ?? '' !!}
        @else
            @include('aFina::manager.tabs.' . $tab)
        @endif
    </main>
</div>
</div>
</body>
</html>
