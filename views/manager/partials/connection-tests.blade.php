@if($tests !== null)
<div class="af-small af-muted">
    @if($tests['warning'] !== null)<div><span class="af-badge is-warn">{{ $ui->t('ui_tests_' . $tests['warning']['code'], ['time' => $ui->time($tests['warning']['since'])]) }}</span></div>@endif
    <div>@if($tests['last'] === null){{ $ui->t('ui_tests_never') }}@else{{ $ui->t('ui_tests_last', ['time' => $ui->time($tests['last']['at']), 'by' => $ui->t('ui_tests_by_' . $tests['last']['by']), 'result' => $ui->t('ui_tests_result_' . $tests['last']['result'])]) }}@endif</div>
    @if($tests['last'] !== null && $tests['last']['by'] === 'automatic' && $tests['last']['message'] !== '')<div>{{ $tests['last']['message'] }}</div>@endif
    @if($tests['last_ok_at'] !== null)<div>{{ $ui->t('ui_tests_worked', ['time' => $ui->time($tests['last_ok_at'])]) }}</div>@endif
    <div>{{ $ui->t('ui_tests_next_' . $tests['next']['state'], ['time' => $tests['next']['at'] === null ? '' : $ui->time($tests['next']['at'])]) }}</div>
</div>
@endif
