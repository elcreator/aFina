{{-- What a change of settings does to each setting: the difference and who is affected. No form. View data: $ui, $items (of a settings preview). --}}
@foreach($items as $item)
    <h3>{{ $item['label'] }} <span class="af-small af-muted">{{ $item['setting']['environment'] }}</span></h3>
    <p class="af-small af-muted">{{ $ui->t('ui_set_scope') }}: <code>{{ $item['setting']['kind'] }}</code>@if($item['setting']['connection_id'] !== '') · <code>{{ $item['setting']['connection_id'] }}</code>@endif · {{ $ui->t('ui_managed_by') }}: {{ $item['managed_by'] }}@if($item['where'] !== '') ({{ $item['where'] }})@endif</p>
    @if($item['problem'] !== null)
        <div class="af-alert af-error" role="alert">{{ $item['problem']['message'] }}</div>
    @endif
    @if($item['changed_outside'])
        <div class="af-alert af-error" role="alert">{{ $ui->t('ui_set_outside_warn') }}</div>
    @endif
    @foreach($item['open_changes'] as $open)
        <p class="af-small af-muted">{{ $ui->t('ui_set_planned_same', ['id' => $open['id'], 'date' => (string) $open['effective_on']]) }}</p>
    @endforeach
    @if($item['hides_change'])
        <div class="af-alert af-warn" role="status">{{ $ui->t('ui_set_hidden_changed') }}</div>
    @endif
    @include('aFina::manager.partials.setting-diff', ['diff' => $item['diff']])
    <h4>{{ $ui->t('ui_set_impact') }}</h4>
    @include('aFina::manager.partials.setting-impact', ['impact' => $item['impact']])
@endforeach
