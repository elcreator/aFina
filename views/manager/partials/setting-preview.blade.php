{{--
    The preview of a change of settings and the form that confirms it. Nothing is saved yet. What the form carries on is
    in $preview['carry']; a value with a hidden part is not carried but entered again. View data: $ui, $preview.
--}}
@php
    $shown = $preview['shown'];
    $date = $preview['date'];
    $later = ($date['effective_on'] ?? '') !== '';
    $revert = $preview['form'] === 'revert';
    $blocked = !$shown['applicable'] || array_filter($shown['items'], static fn ($i) => $i['hides_change'] || $i['problem'] !== null) !== [];
    $again = array_filter($preview['carry'], static fn ($c) => $c['again']) !== [];
    $hiddenChange = array_filter($shown['items'], static fn ($i) => $i['hides_change']) !== [];
    $back = $ui->url(['tab' => $preview['origin']] + $preview['back']);
@endphp
<section class="af-card">
    <h2>{{ $ui->t('ui_set_review') }}</h2>
    <p class="af-note">{{ $ui->t('ui_set_review_intro') }}</p>
    <p><strong>{{ $later ? $ui->t('ui_set_when_on', ['date' => $shown['effective']['date'], 'zone' => $shown['effective']['time_zone']]) : $ui->t('ui_set_when_now') }}</strong></p>
    @foreach($shown['items'] as $item)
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
            <div class="af-alert af-error" role="alert">{{ $ui->t('ui_set_hidden_changed') }}</div>
        @endif
        @include('aFina::manager.partials.setting-diff', ['diff' => $item['diff']])
        <h4>{{ $ui->t('ui_set_impact') }}</h4>
        @include('aFina::manager.partials.setting-impact', ['impact' => $item['impact']])
    @endforeach

    {{-- With a value to enter again, the date is chosen on the form itself. --}}
    @if(!$again)
        <form class="af-form" method="post" action="{{ $ui->action('settings/preview') }}">
            <input type="hidden" name="_token" value="{{ $ui->csrf }}">
            <input type="hidden" name="return" value="{{ http_build_query($preview['back']) }}">
            <input type="hidden" name="form" value="{{ $preview['form'] }}">
            @foreach($preview['carry'] as $field)
                <input type="hidden" name="{{ $field['name'] }}" value="{{ $field['value'] }}">
            @endforeach
            @include('aFina::manager.partials.setting-date', ['date' => $date])
            <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_set_update_preview') }}</button>
        </form>
    @endif

    @if($blocked)
        <p class="af-muted">{{ $ui->t($hiddenChange ? 'ui_set_hidden_changed' : 'ui_set_nothing_to_confirm') }}</p>
    @else
        <form class="af-form" method="post" action="{{ $ui->action('settings/confirm') }}">
            <input type="hidden" name="_token" value="{{ $ui->csrf }}">
            <input type="hidden" name="return" value="{{ http_build_query($preview['back']) }}">
            <input type="hidden" name="form" value="{{ $preview['form'] }}">
            <input type="hidden" name="token" value="{{ $shown['token'] }}">
            @if($preview['form'] === 'mapping_delete')<input type="hidden" name="confirm" value="1">@endif
            @if($later)
                <input type="hidden" name="effective_on" value="{{ $date['effective_on'] }}">
                <input type="hidden" name="time_zone" value="{{ $date['time_zone'] ?? '' }}">
            @endif
            @foreach($preview['carry'] as $field)
                @if($field['again'])
                    <label>{{ $ui->t('ui_set_enter_again') }}: <code>{{ $field['name'] }}</code><input type="text" name="{{ $field['name'] }}" value="" required autocomplete="off"></label>
                @else
                    <input type="hidden" name="{{ $field['name'] }}" value="{{ $field['value'] }}">
                @endif
            @endforeach
            <p class="af-small af-muted">{{ $ui->t($later || $revert ? 'ui_set_stores_only' : 'ui_set_wakes_note') }}</p>
            <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
            <button type="submit" class="af-btn">{{ $ui->t($revert ? 'ui_set_confirm_revert' : ($later ? 'ui_set_confirm_plan' : 'ui_set_confirm')) }}</button>
        </form>
    @endif
    <p><a href="{{ $back }}">{{ $ui->t('ui_set_back') }}</a></p>
</section>
