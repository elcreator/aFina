@php
    $list = $data['list'] ?? null;
    $statuses = ['queued', 'running', 'retry', 'parked', 'succeeded', 'dead', 'ignored', 'cancelled'];
    $badge = ['succeeded' => 'is-ok', 'dead' => 'is-bad', 'retry' => 'is-warn', 'parked' => 'is-warn', 'ignored' => '', 'cancelled' => ''];
@endphp
<form class="af-filters" method="get" action="{{ $ui->moduleUrl }}">
    <input type="hidden" name="tab" value="deliveries">
    <label>{{ $ui->t('ui_consumer') }}
        <select name="consumer"><option value="">{{ $ui->t('ui_all') }}</option>
            @foreach($data['consumers'] ?? [] as $consumer)<option value="{{ $consumer }}" @selected(($filters['consumer'] ?? '') === $consumer)>{{ $consumer }}</option>@endforeach
        </select>
    </label>
    <label>{{ $ui->t('ui_status') }}
        <select name="status"><option value="">{{ $ui->t('ui_all') }}</option>
            @foreach($statuses as $status)<option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ $ui->t('status_' . $status) }}</option>@endforeach
        </select>
    </label>
    <label>{{ $ui->t('ui_error_code') }}<input type="text" name="code" value="{{ $filters['code'] ?? '' }}" placeholder="UNMAPPED_PRODUCT"></label>
    <label>{{ $ui->t('ui_order') }}<input type="text" name="order" value="{{ $filters['order'] ?? '' }}"></label>
    <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_filter') }}</button>
    <a href="{{ $ui->url(['tab' => 'deliveries']) }}">{{ $ui->t('ui_reset') }}</a>
</form>

@if($canManage)
    @if(($filters['code'] ?? '') !== '')
        <details class="af-act"><summary>{{ $ui->t('ui_retry_code', ['code' => strtoupper($filters['code'])]) }}</summary>
            <form class="af-form" method="post" action="{{ $ui->action('deliveries/retry') }}">
                @include('aFina::manager.partials.form')
                <input type="hidden" name="code" value="{{ $filters['code'] }}">
                <input type="hidden" name="consumer" value="{{ $filters['consumer'] ?? '' }}">
                <p class="af-small">{{ $ui->t('ui_retry_code_hint') }}</p>
                <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                <button type="submit" class="af-btn">{{ $ui->t('ui_retry_code', ['code' => strtoupper($filters['code'])]) }}</button>
            </form>
        </details>
    @endif
    <details class="af-act"><summary>{{ $ui->t('ui_wake') }}</summary>
        <form class="af-form" method="post" action="{{ $ui->action('deliveries/wake') }}">
            @include('aFina::manager.partials.form')
            <input type="hidden" name="consumer" value="{{ $filters['consumer'] ?? '' }}">
            <p class="af-small">{{ $ui->t('ui_wake_hint') }}</p>
            <label>{{ $ui->t('ui_subject') }}<input type="text" name="subject" required maxlength="400" placeholder="scommerce:order:42"></label>
            <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
            <button type="submit" class="af-btn">{{ $ui->t('ui_wake') }}</button>
        </form>
    </details>
@endif

@if(($data['show_failure'] ?? null) !== null)
    @php($problem = $ui->failure($data['show_failure']))
    <div class="af-alert af-error" role="alert"><strong>{{ $problem['title'] }}</strong> {{ $problem['detail'] }}</div>
@endif
@if(($data['show'] ?? null) !== null)
    @php($d = $data['show'])
    <section class="af-card">
        <h3>{{ $ui->t('ui_delivery_details') }} <a class="af-small" href="{{ $ui->url(['delivery' => null]) }}">{{ $ui->t('ui_close') }}</a></h3>
        <p><code>{{ $d['id'] }}</code> · {{ $d['consumer'] }} · <span class="af-badge {{ $badge[$d['status']] ?? '' }}">{{ $ui->t('status_' . $d['status']) }}</span> · {{ $ui->t('ui_attempts', ['n' => $d['attempts']]) }}</p>
        <p>{{ $d['event']['type'] }} · {{ $d['event']['entity'] }} · {{ $ui->t('ui_occurred_at', ['time' => $ui->time($d['event']['occurred_at'])]) }}</p>
        @if($d['park'] !== null)
            <div class="af-alert af-warn">
                <strong>{{ $ui->t('ui_parked_title') }}</strong> <code>{{ $d['park']['code'] }}</code> {{ $d['park']['reason'] }}
                <div class="af-small">{{ $ui->t('ui_parked_waits_for', ['subjects' => implode(', ', $d['park']['waits_for'])]) }}</div>
                <div class="af-small">{{ $ui->t('ui_parked_since', ['time' => $ui->time($d['park']['since'])]) }} · {{ $ui->t('ui_parked_until', ['time' => $ui->time($d['park']['until'])]) }}@if($d['next_at']) · {{ $ui->t('ui_next_check', ['time' => $ui->time($d['next_at'])]) }}@endif</div>
            </div>
        @endif
        @if($d['remedy'])<div class="af-alert af-warn"><strong>{{ $ui->t('ui_what_to_do') }}</strong> {{ $d['remedy'] }}</div>@endif
        @if($d['error'])<pre>{{ $d['error'] }}</pre>@endif
        @if($d['event']['view'] !== null)
            <details><summary>{{ $ui->t('ui_event_view') }}</summary><pre>{{ $ui->json($d['event']['view']) }}</pre></details>
        @endif
        @if($d['actions'] !== [])
            <h3>{{ $ui->t('ui_history') }}</h3>
            <table class="af-table">
                <thead><tr><th>{{ $ui->t('ui_time') }}</th><th>{{ $ui->t('ui_action') }}</th><th>{{ $ui->t('ui_actor') }}</th><th>{{ $ui->t('ui_reason') }}</th></tr></thead>
                <tbody>@foreach($d['actions'] as $a)<tr><td>{{ $ui->time($a['at']) }}</td><td>{{ $a['action'] }}</td><td>{{ $a['actor'] }}</td><td>{{ $a['reason'] }}</td></tr>@endforeach</tbody>
            </table>
        @endif
    </section>
@endif

@if($list !== null)
    <p class="af-muted">{{ $ui->t('ui_found', ['n' => $list['total']]) }}</p>
    @if($list['deliveries'] !== [])
        <div class="af-wrap"><table class="af-table">
            <thead><tr>
                <th>{{ $ui->t('ui_updated') }}</th><th>{{ $ui->t('ui_consumer') }}</th><th>{{ $ui->t('ui_event') }}</th><th>{{ $ui->t('ui_status') }}</th>
                <th>{{ $ui->t('ui_error_code') }}</th><th>{{ $ui->t('ui_what_to_do') }}</th><th></th>
            </tr></thead>
            <tbody>
            @foreach($list['deliveries'] as $d)
                <tr>
                    <td class="af-small">{{ $ui->time($d['updated_at']) }}</td>
                    <td>{{ $d['consumer'] }}@if($d['lane'] === 'history')<div class="af-small af-muted">{{ $ui->t('ui_lane_history') }}</div>@endif</td>
                    <td>{{ $d['event']['type'] }}<div class="af-small af-muted">{{ $d['event']['entity'] }}</div></td>
                    <td><span class="af-badge {{ $badge[$d['status']] ?? '' }}">{{ $ui->t('status_' . $d['status']) }}</span><div class="af-small af-muted">{{ $ui->t('ui_attempts', ['n' => $d['attempts']]) }}</div>
                        @if($d['status'] === 'parked' && $d['park'] !== null)
                            <div class="af-small af-muted">{{ $ui->t('ui_parked_waits_for', ['subjects' => implode(', ', $d['park']['waits_for'])]) }}</div>
                            <div class="af-small af-muted">{{ $ui->t('ui_parked_since', ['time' => $ui->time($d['park']['since'])]) }}</div>
                            <div class="af-small af-muted">{{ $ui->t('ui_parked_until', ['time' => $ui->time($d['park']['until'])]) }}</div>
                        @endif
                    </td>
                    <td>@if($d['error_code'])<code>{{ $d['error_code'] }}</code>@endif</td>
                    <td>
                        @if($d['status'] === 'parked' && $d['park'] !== null)<div>{{ $d['park']['reason'] }}</div>@endif
                        {{ $d['remedy'] }}
                        @if($d['error'])<details><summary class="af-small">{{ $ui->t('ui_error') }}</summary><pre>{{ $d['error'] }}</pre></details>@endif
                    </td>
                    <td>
                        <a href="{{ $ui->url(['delivery' => $d['id']]) }}">{{ $ui->t('ui_details') }}</a>
                        @if($canManage && in_array($d['status'], ['dead', 'ignored'], true))
                            <details class="af-act"><summary>{{ $ui->t('ui_redeliver') }}</summary>
                                <form class="af-form" method="post" action="{{ $ui->action('deliveries/redeliver') }}">
                                    @include('aFina::manager.partials.form')
                                    <input type="hidden" name="delivery" value="{{ $d['id'] }}">
                                    <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                                    <button type="submit" class="af-btn">{{ $ui->t('ui_redeliver') }}</button>
                                </form>
                            </details>
                        @endif
                        @if($canManage && in_array($d['status'], ['queued', 'retry', 'parked'], true))
                            <details class="af-act"><summary>{{ $ui->t('ui_retry_now') }}</summary>
                                <form class="af-form" method="post" action="{{ $ui->action('deliveries/retry-now') }}">
                                    @include('aFina::manager.partials.form')
                                    <input type="hidden" name="delivery" value="{{ $d['id'] }}">
                                    <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                                    <button type="submit" class="af-btn">{{ $ui->t('ui_retry_now') }}</button>
                                </form>
                            </details>
                        @endif
                        @if($canManage && in_array($d['status'], ['queued', 'retry', 'parked', 'dead'], true))
                            <details class="af-act"><summary>{{ $ui->t('ui_ignore') }}</summary>
                                <form class="af-form" method="post" action="{{ $ui->action('deliveries/ignore') }}">
                                    @include('aFina::manager.partials.form')
                                    <input type="hidden" name="delivery" value="{{ $d['id'] }}">
                                    <p class="af-small">{{ $ui->t('ui_ignore_warning') }}</p>
                                    <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                                    <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_confirm_irreversible') }}</label>
                                    <button type="submit" class="af-btn is-danger">{{ $ui->t('ui_ignore') }}</button>
                                </form>
                            </details>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
        @include('aFina::manager.partials.pager', ['page' => $list['page'], 'more' => $list['has_more']])
    @endif
@endif
