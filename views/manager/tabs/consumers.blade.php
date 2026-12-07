@php
    $consumers = $data['consumers'] ?? [];
@endphp
<p class="af-note">{{ $ui->t('ui_consumers_intro') }}</p>
@if($consumers === [])
    <p class="af-muted">{{ $ui->t('ui_consumers_none') }}</p>
@endif
@foreach($consumers as $c)
    <section class="af-card" style="margin-bottom:.75rem">
        <h3>
            {{ $c['consumer'] }}
            @if(!$c['subscribed'])<span class="af-badge">{{ $ui->t('ui_not_subscribed') }}</span>@endif
            @if($c['subscribed'] && !$c['handled_here'])<span class="af-badge is-warn">{{ $ui->t('ui_not_handled_here') }}</span>@endif
            <a class="af-small" href="{{ $ui->url(['tab' => 'deliveries', 'consumer' => $c['consumer']]) }}">{{ $ui->t('tab_deliveries') }}</a>
        </h3>
        @if($c['subscribed'])
            <p class="af-small af-muted">
                {{ $ui->t('ui_event_types') }}: {{ implode(', ', $c['event_types']) ?: '*' }}
                @if($c['environment']) · {{ $ui->t('ui_environment') }}: {{ $c['environment'] }}@endif
            </p>
        @endif
        @if($c['deliveries'] !== [])
            <p class="af-small">@foreach($c['deliveries'] as $status => $n)<span class="af-badge {{ $status === 'dead' ? 'is-bad' : '' }}">{{ $ui->t('status_' . $status) }}: {{ $n }}</span> @endforeach</p>
        @endif

        <table class="af-table">
            <thead><tr><th>{{ $ui->t('ui_lane') }}</th><th>{{ $ui->t('ui_status') }}</th><th></th></tr></thead>
            <tbody>
            <tr>
                <td>{{ $ui->t('ui_lane_live') }}</td>
                <td>
                    @if($c['paused'])
                        <span class="af-badge is-warn">{{ $ui->t('ui_paused') }}</span>
                        <div class="af-small">{{ $c['pause_reason'] }}</div>
                        <div class="af-small af-muted">{{ $ui->t('ui_paused_since', ['time' => $ui->time($c['paused_at'])]) }} · {{ $ui->t('ui_next_probe') }}: {{ $ui->time($c['next_probe_at']) }}</div>
                    @elseif(($c['live_retrying'] ?? 0) > 0)
                        <span class="af-badge is-warn">{{ $ui->t('ui_retrying') }}</span>
                        <div class="af-small af-muted">{{ $ui->t('ui_live_retrying', ['n' => $c['live_retrying']]) }}</div>
                    @else
                        <span class="af-badge is-ok">{{ $ui->t('ui_running') }}</span>
                    @endif
                </td>
                <td>
                    @if($canManage && $c['paused'])
                        <form class="af-form" method="post" action="{{ $ui->action('consumers/resume') }}">
                            @include('aFina::manager.partials.form')
                            <input type="hidden" name="consumer" value="{{ $c['consumer'] }}">
                            <input type="hidden" name="lane" value="live">
                            <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                            <button type="submit" class="af-btn">{{ $ui->t('ui_resume') }}</button>
                        </form>
                    @elseif(!$c['paused'])
                        <span class="af-small af-muted">{{ $ui->t('ui_live_pause_note') }}</span>
                    @endif
                </td>
            </tr>
            <tr>
                <td>{{ $ui->t('ui_lane_history') }}</td>
                <td>
                    @if($c['history_lane']['paused'])
                        <span class="af-badge is-warn">{{ $ui->t('ui_paused') }}</span>
                        <div class="af-small af-muted">{{ $ui->t('ui_paused_since', ['time' => $ui->time($c['history_lane']['paused_at'])]) }}</div>
                    @else
                        <span class="af-badge is-ok">{{ $ui->t('ui_running') }}</span>
                        @if($c['history_lane']['next_batch_at'])<div class="af-small af-muted">{{ $ui->t('ui_next_batch', ['time' => $ui->time($c['history_lane']['next_batch_at'])]) }}</div>@endif
                    @endif
                </td>
                <td>
                    @if($canManage)
                        <form class="af-form" method="post" action="{{ $ui->action($c['history_lane']['paused'] ? 'consumers/resume' : 'consumers/pause') }}">
                            @include('aFina::manager.partials.form')
                            <input type="hidden" name="consumer" value="{{ $c['consumer'] }}">
                            <input type="hidden" name="lane" value="history">
                            <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                            <button type="submit" class="af-btn {{ $c['history_lane']['paused'] ? '' : 'is-plain' }}">{{ $ui->t($c['history_lane']['paused'] ? 'ui_resume_history' : 'ui_pause_history') }}</button>
                        </form>
                    @endif
                </td>
            </tr>
            </tbody>
        </table>

        @if($c['recent_actions'] !== [])
            <h3>{{ $ui->t('ui_history') }}</h3>
            <table class="af-table">
                <thead><tr><th>{{ $ui->t('ui_time') }}</th><th>{{ $ui->t('ui_action') }}</th><th>{{ $ui->t('ui_actor') }}</th><th>{{ $ui->t('ui_reason') }}</th></tr></thead>
                <tbody>@foreach($c['recent_actions'] as $a)<tr><td class="af-small">{{ $ui->time($a['at']) }}</td><td>{{ $a['action'] }}</td><td>{{ $a['actor'] }}</td><td>{{ $a['reason'] }}</td></tr>@endforeach</tbody>
            </table>
        @endif
    </section>
@endforeach
