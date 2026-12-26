@php
    $h = $data['health'] ?? null;
@endphp
@if(($issuerProblems ?? []) !== [])
    @include('aFina::manager.partials.issuer-problems', ['problems' => $issuerProblems, 'link' => true])
@endif
@if($h)
    @php
        $state = $h['worker_state'];
        $beats = array_column($h['workers'], null, 'worker');
        $badge = ['running' => 'is-ok', 'stale' => 'is-warn', 'never' => 'is-bad'];
    @endphp
    <section class="af-cards">
        @foreach(['deliver' => 'ui_worker_deliver', 'jobs' => 'ui_worker_jobs'] as $worker => $label)
            <div class="af-card">
                <h3>{{ $ui->t($label) }}</h3>
                <p><span class="af-badge {{ $badge[$state[$worker]] }}">{{ $ui->t('ui_worker_' . $state[$worker]) }}</span></p>
                @if(isset($beats[$worker]))
                    <p class="af-small af-muted">{{ $ui->t('ui_last_beat', ['age' => $ui->age($beats[$worker]['age_seconds'])]) }}</p>
                @endif
            </div>
        @endforeach
        @if(($data['setup'] ?? null) !== null && $data['setup']['installed'])
            <div class="af-card">
                <h3>{{ $ui->t('ui_setup_title') }}</h3>
                @if($data['setup']['ran_at'] === null)
                    <p>{{ $ui->t('ui_setup_never') }}</p>
                @else
                    @include('aFina::manager.partials.setup-counts', ['summary' => $data['setup'], 'link' => false])
                    @if($data['setup']['stale'])<p class="af-small">{{ $ui->t('ui_setup_stale') }}</p>@endif
                @endif
                @if(isset($data['setup']['advice']))
                    @include('aFina::manager.partials.advice-counts', ['counts' => $data['setup']['advice'], 'known' => $data['setup']['advice_known'] ?? true])
                @endif
                <p class="af-small"><a href="{{ $ui->url(['tab' => 'setup']) }}">{{ $ui->t('ui_setup_link') }}</a></p>
            </div>
        @endif
        @if(($h['reviews_open'][\Elcreator\aFina\Periods\AgentDecisions::KEY] ?? 0) > 0)
            <div class="af-card">
                <h3>{{ $ui->t('review_agent_decisions') }}</h3>
                <p><span class="af-badge is-warn">{{ $ui->t('ui_agent_decisions_open', ['n' => $h['reviews_open'][\Elcreator\aFina\Periods\AgentDecisions::KEY]]) }}</span></p>
                @if(($data['holds']['held'] ?? 0) > 0)<p class="af-small">{{ $ui->t('ui_agent_holds', ['n' => $data['holds']['held'], 'until' => $data['holds']['until']]) }}</p>@endif
                <p class="af-small"><a href="{{ $ui->url(['tab' => 'reviews', 'source' => \Elcreator\aFina\Periods\AgentDecisions::KEY]) }}">{{ $ui->t('ui_agent_decisions_link') }}</a></p>
            </div>
        @endif
        <div class="af-card">
            <h3>{{ $ui->t('ui_queue') }}</h3>
            <dl>
                @foreach(['queued', 'retry', 'parked', 'running', 'dead', 'history_pending'] as $key)
                    <dt>{{ $ui->t('ui_queue_' . $key) }}</dt><dd>{{ $h['queue'][$key] ?? 0 }}</dd>
                @endforeach
                <dt>{{ $ui->t('ui_lag') }}</dt><dd>{{ $h['lag_seconds'] > 0 ? $ui->age($h['lag_seconds']) : '—' }}</dd>
            </dl>
        </div>
        <div class="af-card">
            <h3>{{ $ui->t('ui_errors_title', ['hours' => $h['errors']['hours']]) }}</h3>
            <p><span class="af-badge {{ $h['errors']['dead'] > 0 ? 'is-bad' : 'is-ok' }}">{{ $ui->t('ui_errors_dead', ['n' => $h['errors']['dead']]) }}</span></p>
            @if($h['errors']['dead'] > 0)
                <p class="af-small"><a href="{{ $ui->url(['tab' => 'deliveries', 'status' => 'dead']) }}">{{ $ui->t('ui_open_dead') }}</a></p>
            @endif
        </div>
    </section>

    @if(($data['holds']['failed'] ?? 0) + ($data['holds']['unknown'] ?? 0) > 0 || ($data['holds']['bad_address'] ?? false))
        <div class="af-alert af-warn" style="margin-top:1rem">
            <strong>{{ $ui->t('ui_agent_notice_problem') }}</strong>
            <ul>
                @if($data['holds']['bad_address'])<li>{{ $ui->t('ui_agent_notice_bad') }}</li>@endif
                @if($data['holds']['failed'] > 0)<li>{{ $ui->t('ui_agent_notice_failed', ['n' => $data['holds']['failed'], 'tries' => \Elcreator\aFina\Periods\AgentHoldNotices::MAX_TRIES]) }}</li>@endif
                @if($data['holds']['unknown'] > 0)<li>{{ $ui->t('ui_agent_notice_unknown', ['n' => $data['holds']['unknown']]) }}</li>@endif
            </ul>
        </div>
    @endif

    @if(!empty($h['jobs_unhandled']))
        <div class="af-alert af-warn" style="margin-top:1rem">
            <strong>{{ $ui->t('ui_jobs_unhandled_title') }}</strong>
            <ul>
                @foreach($h['jobs_unhandled'] as $type => $n)
                    <li>{{ $ui->t('ui_jobs_unhandled', ['type' => $type, 'n' => $n]) }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if($state['deliver'] !== 'running' || $state['jobs'] !== 'running')
        <div class="af-alert af-warn" style="margin-top:1rem">
            <strong>{{ $ui->t('ui_worker_hint_title') }}</strong>
            @if($state['deliver'] !== 'running')
                <p>{{ $ui->t('ui_worker_hint_deliver') }}</p>
                <pre>* * * * * cd /path/to/site/core &amp;&amp; php artisan afina:deliver --max-seconds=55</pre>
            @endif
            @if($state['jobs'] !== 'running')
                <p>{{ $ui->t('ui_worker_hint_jobs') }}</p>
                <pre>* * * * * cd /path/to/site/core &amp;&amp; php artisan schedule:run</pre>
            @endif
        </div>
    @endif

    @if(in_array($h['secret'], ['missing', 'unreadable', 'invalid'], true))
        <div class="af-alert af-warn" style="margin-top:1rem">
            <strong>{{ $ui->t('ui_secret_' . $h['secret'] . '_title') }}</strong>
            <p>{{ $ui->t('ui_secret_' . $h['secret'] . '_hint') }}</p>
        </div>
    @endif

    <h2>{{ $ui->t('ui_paused_title') }}</h2>
    @if($h['paused_consumers'] === [] && $h['history_paused'] === [])
        <p class="af-muted">{{ $ui->t('ui_paused_none') }}</p>
    @else
        <div class="af-wrap"><table class="af-table">
            <thead><tr><th>{{ $ui->t('ui_consumer') }}</th><th>{{ $ui->t('ui_lane') }}</th><th>{{ $ui->t('ui_reason') }}</th><th>{{ $ui->t('ui_paused_at') }}</th><th>{{ $ui->t('ui_next_probe') }}</th></tr></thead>
            <tbody>
            @foreach($h['paused_consumers'] as $p)
                <tr><td><a href="{{ $ui->url(['tab' => 'consumers']) }}">{{ $p['consumer_id'] }}</a></td><td>{{ $ui->t('ui_lane_live') }}</td><td>{{ $p['reason'] }}</td><td>{{ $ui->time($p['paused_at']) }}</td><td>{{ $ui->time($p['next_probe_at']) }}</td></tr>
            @endforeach
            @foreach($h['history_paused'] as $consumer)
                <tr><td><a href="{{ $ui->url(['tab' => 'consumers']) }}">{{ $consumer }}</a></td><td>{{ $ui->t('ui_lane_history') }}</td><td></td><td></td><td></td></tr>
            @endforeach
            </tbody>
        </table></div>
    @endif

    @if($h['errors']['by_code'] !== [])
        <h2>{{ $ui->t('ui_errors_by_code') }}</h2>
        <div class="af-wrap"><table class="af-table">
            <thead><tr><th>{{ $ui->t('ui_error_code') }}</th><th>{{ $ui->t('ui_count') }}</th></tr></thead>
            <tbody>
            @foreach($h['errors']['by_code'] as $code => $n)
                <tr>
                    <td>@if($code === 'unspecified'){{ $ui->t('ui_code_unspecified') }}@else<a href="{{ $ui->url(['tab' => 'deliveries', 'status' => 'dead', 'code' => $code]) }}"><code>{{ $code }}</code></a>@endif</td>
                    <td class="num">{{ $n }}</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
        <h3>{{ $ui->t('ui_errors_by_consumer') }}</h3>
        <div class="af-wrap"><table class="af-table">
            <thead><tr><th>{{ $ui->t('ui_consumer') }}</th><th>{{ $ui->t('ui_count') }}</th></tr></thead>
            <tbody>
            @foreach($h['errors']['by_consumer'] as $consumer => $n)
                <tr><td><a href="{{ $ui->url(['tab' => 'deliveries', 'status' => 'dead', 'consumer' => $consumer]) }}">{{ $consumer }}</a></td><td class="num">{{ $n }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
    @endif

    <h2>{{ $ui->t('ui_components') }}</h2>
    <div class="af-wrap"><table class="af-table">
        <tbody>
            <tr><th>{{ $ui->t('ui_version') }}</th><td><code>{{ $h['version'] }}</code></td></tr>
            <tr><th>{{ $ui->t('ui_component_finance') }}</th><td>{{ $ui->t($h['finance'] ? 'ui_yes' : 'ui_no') }}</td></tr>
            <tr><th>{{ $ui->t('ui_component_scommerce') }}</th><td>{{ $ui->t($h['scommerce']['adapter'] ? 'ui_yes' : 'ui_no') }}</td></tr>
            <tr><th>{{ $ui->t('ui_component_payment_methods') }}</th><td>{{ $ui->t($h['scommerce']['payment_methods'] ? 'ui_yes' : 'ui_no') }}</td></tr>
            @if($h['remote_transport'])
                <tr><th>{{ $ui->t('ui_component_remote') }}</th><td>{{ $ui->t('ui_yes') }}</td></tr>
            @endif
            <tr><th>{{ $ui->t('ui_component_secret') }}</th><td>{{ $ui->t('ui_secret_' . $h['secret']) }}</td></tr>
        </tbody>
    </table></div>
@endif
