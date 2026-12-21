@php
    $list = $data['list'];
    $tone = ['due' => '', 'overdue' => 'is-bad', 'blocked' => 'is-bad', 'skipped' => 'is-warn', 'unknown' => 'is-warn', 'manually_fulfilled' => 'is-ok', 'verified' => 'is-ok'];
    $current = $list['state'] ?? 'outstanding';
@endphp
@include('aFina::manager.partials.advice-notice')
<form class="af-filters" method="get" action="{{ $ui->moduleUrl }}">
    <input type="hidden" name="tab" value="obligations">
    <label>{{ $ui->t('ui_obligation_source') }}
        <select name="source"><option value="">{{ $ui->t('ui_all') }}</option>
            @foreach($list['choices'] as $s)<option value="{{ $s['source'] }}" @selected(($filters['source'] ?? '') === $s['source'])>{{ $ui->label($s['label']) }}</option>@endforeach
        </select>
    </label>
    <label>{{ $ui->t('ui_obligation_state') }}
        <select name="state">
            @foreach(['outstanding', 'all', ...$list['states']] as $state)<option value="{{ $state }}" @selected(($filters['state'] ?? 'outstanding') === $state)>{{ $ui->t('ui_obligation_state_' . $state) }}</option>@endforeach
        </select>
    </label>
    <label>{{ $ui->t('ui_obligation_entity') }}<input type="text" name="entity" value="{{ $filters['entity'] ?? '' }}"></label>
    <label>{{ $ui->t('ui_obligation_connection') }}<input type="text" name="connection" value="{{ $filters['connection'] ?? '' }}"></label>
    <label>{{ $ui->t('ui_obligation_environment') }}
        <select name="environment"><option value="">{{ $ui->t('ui_all') }}</option>
            @foreach(['live', 'test'] as $env)<option value="{{ $env }}" @selected(($filters['environment'] ?? '') === $env)>{{ $env }}</option>@endforeach
        </select>
    </label>
    <label>{{ $ui->t('ui_order') }}<input type="text" name="order" value="{{ $filters['order'] ?? '' }}"></label>
    <label>{{ $ui->t('ui_obligation_period') }}<input type="text" name="period" value="{{ $filters['period'] ?? '' }}" placeholder="2027-01" maxlength="7"></label>
    <label>{{ $ui->t('ui_obligation_code') }}<input type="text" name="code" value="{{ $filters['code'] ?? '' }}"></label>
    <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_filter') }}</button>
    <a href="{{ $ui->url(['tab' => 'obligations']) }}">{{ $ui->t('ui_reset') }}</a>
</form>
<p class="af-note">{{ $ui->t('ui_obligations_intro') }}@if(!$list['can_see_amounts']) {{ $ui->t('ui_obligations_amounts') }}@endif</p>
<p>
    <span class="af-badge {{ $list['outstanding'] > 0 ? 'is-bad' : 'is-ok' }}">{{ $ui->t('ui_obligations_outstanding', ['n' => $list['outstanding']]) }}</span>
</p>
@if($list['unscoped'] !== [])
    <p class="af-small af-muted">{{ $ui->t('ui_obligations_unscoped', ['sources' => implode(', ', $list['unscoped'])]) }}</p>
@endif
@foreach($list['sources'] as $s)
    <section class="af-card" style="margin-bottom:.75rem">
        <h3>{{ $ui->label($s['label']) }}
            @foreach($s['counts'] as $state => $n)<span class="af-badge {{ $tone[$state] ?? '' }}">{{ $ui->t('ui_obligation_state_' . $state) }}: {{ $n }}</span> @endforeach
        </h3>
        @if($s['failed'])
            <p class="af-small af-muted">{{ $ui->t('ui_obligation_failed') }}</p>
        @elseif($s['items'] === [])
            <p class="af-small af-muted">{{ $ui->t('ui_obligation_empty') }}</p>
        @else
            <table class="af-table">
                <thead><tr><th>{{ $ui->t('ui_obligation_duty') }}</th><th>{{ $ui->t('ui_obligation_state') }}</th><th>{{ $ui->t('ui_obligation_due') }}</th><th>{{ $ui->t('ui_obligation_checked') }}</th><th></th></tr></thead>
                <tbody>
                @foreach($s['items'] as $o)
                    <tr>
                        <td>
                            <div>{{ $ui->label($o['title'], $o['title_params']) }}
                                @foreach($o['flags'] as $flag)<span class="af-badge is-warn">{{ $ui->t('ui_obligation_flag_' . $flag) }}</span> @endforeach
                            </div>
                            @if($o['origin'] !== '')<div class="af-small af-muted">{{ $ui->t('ui_obligation_origin') }}: {{ $ui->label($o['origin']) }}</div>@endif
                            <div class="af-small af-muted">
                                @if($o['legal_entity'])<span>{{ $ui->t('ui_obligation_entity') }} <code>{{ $o['legal_entity'] }}</code></span> @endif
                                @if($o['connection_id'])<span>{{ $ui->t('ui_obligation_connection') }} <code>{{ $o['connection_id'] }}</code></span> @endif
                                @if($o['provider'])<span>{{ $o['provider'] }}</span> @endif
                                @if($o['environment'])<span class="af-badge {{ $o['environment'] === 'live' ? 'is-ok' : '' }}">{{ $o['environment'] }}</span> @endif
                                @if($o['order'])<span>{{ $ui->t('ui_order') }} <code>{{ $o['order'] }}</code></span> @endif
                                @if($o['period'])<span>{{ $ui->t('ui_obligation_period') }} {{ $o['period'] }}</span> @endif
                                @if(isset($o['amount_minor']))<span>{{ $ui->money($o['amount_minor'], $o['currency']) }}</span> @endif
                            </div>
                            @if($o['remedy'] !== '' && $o['outstanding'])<div class="af-small">{{ $ui->label($o['remedy']) }}</div>@endif
                            @foreach($o['details'] as $name => $value)@if($value !== null && $value !== '')<span class="af-small af-muted">{{ $name }}: {{ $value }} </span>@endif @endforeach
                            @if($o['evidence'])<div class="af-small"><strong>{{ $ui->t('ui_obligation_evidence') }}</strong> {{ $o['evidence'] }}</div>@endif
                            @include('aFina::manager.partials.review-extras', ['item' => ['links' => $o['links']]])
                        </td>
                        <td><span class="af-badge {{ $tone[$o['state']] ?? '' }}">{{ $ui->t('ui_obligation_state_' . $o['state']) }}</span></td>
                        <td>@if($o['due_date']){{ $o['due_date'] }}@endif</td>
                        <td>@if($o['last_checked_at']){{ $ui->time($o['last_checked_at']) }}@else<span class="af-muted">{{ $ui->t('ui_obligation_never_checked') }}</span>@endif</td>
                        <td>
                            @if(isset($o['manual']))
                                <div class="af-small">{{ $ui->t('ui_obligation_manual', ['at' => $ui->time($o['manual']['at'])]) }}</div>
                                @if($canManage)
                                    <div class="af-small">{{ $ui->t('ui_obligation_manual_by') }} {{ $o['manual']['by'] }}</div>
                                    <div class="af-small">{{ $ui->t('ui_reason') }}: {{ $o['manual']['reason'] ?? $ui->t('ui_obligation_none_given') }}</div>
                                    <div class="af-small">{{ $ui->t('ui_obligation_evidence') }}: {{ $o['manual']['evidence'] ?? $ui->t('ui_obligation_none_given') }}</div>
                                    <details class="af-act"><summary>{{ $ui->t('ui_obligation_reopen') }}</summary>
                                        <form class="af-form" method="post" action="{{ $ui->action('obligations/reopen') }}">
                                            @include('aFina::manager.partials.form')
                                            <input type="hidden" name="source" value="{{ $o['source'] }}">
                                            <input type="hidden" name="ref" value="{{ $o['ref'] }}">
                                            <p class="af-small">{{ $ui->t('ui_obligation_reopen_note') }}</p>
                                            <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                                            <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_obligation_confirm') }}</label>
                                            <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_obligation_reopen') }}</button>
                                        </form>
                                    </details>
                                @endif
                            @elseif($canManage && $o['outstanding'] && $o['manual_allowed'])
                                <details class="af-act"><summary>{{ $ui->t('ui_obligation_fulfil') }}</summary>
                                    <form class="af-form" method="post" action="{{ $ui->action('obligations/fulfil') }}">
                                        @include('aFina::manager.partials.form')
                                        <input type="hidden" name="source" value="{{ $o['source'] }}">
                                        <input type="hidden" name="ref" value="{{ $o['ref'] }}">
                                        <p class="af-small">{{ $ui->t('ui_obligation_fulfil_note') }}</p>
                                        <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                                        <label>{{ $ui->t('ui_obligation_evidence') }}<input type="text" name="evidence" required maxlength="500" placeholder="{{ $ui->t('ui_obligation_evidence_hint') }}"></label>
                                        <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_obligation_confirm') }}</label>
                                        <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_obligation_fulfil') }}</button>
                                    </form>
                                </details>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </section>
@endforeach
@include('aFina::manager.partials.pager', ['page' => $list['page'], 'more' => $list['has_more']])
