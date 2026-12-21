{{-- How many setup checks have which answer. View data: $ui, $summary (Admin\SetupAdmin::summary()), $link (whether each number filters the tab). --}}
@php($badges = ['blocked' => 'is-bad', 'attention' => 'is-warn', 'unknown' => '', 'passed' => 'is-ok', 'inapplicable' => ''])
<p><strong>{{ $ui->t('ui_setup_progress', ['passed' => $summary['passed'], 'applicable' => $summary['applicable']]) }}</strong></p>
<p>
    @foreach($badges as $status => $class)
        @if($link)<a href="{{ $ui->url(['status' => $status]) }}" style="text-decoration:none">@endif<span class="af-badge {{ $class }}" data-count="{{ $status }}">{{ $ui->t('ui_setup_status_' . $status) }}: {{ $summary['counts'][$status] }}</span>@if($link)</a>@endif
    @endforeach
</p>
