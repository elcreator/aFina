@php($param ??= 'page')
@if($page > 1 || $more)
    <nav class="af-pager">
        @if($page > 1)<a href="{{ $ui->url([$param => $page > 2 ? $page - 1 : null]) }}">{{ $ui->t('ui_prev') }}</a>@endif
        <span class="af-muted">{{ $ui->t('ui_page', ['n' => $page]) }}</span>
        @if($more)<a href="{{ $ui->url([$param => $page + 1]) }}">{{ $ui->t('ui_next') }}</a>@endif
    </nav>
@endif
