{{--
    The history of settings: changes that wait for their date or a person, the latest changes with who made them and
    why, one change with the versions it made, and the preview of a change before it is confirmed. Nothing here shows
    a hidden value. View data: $data (overview, preview, forbidden, failure, detail).
--}}
@php
    $overview = $data['overview'] ?? null;
    $preview = $data['preview'] ?? null;
    $detail = $data['detail'] ?? null;
    $badge = ['applied' => 'is-ok', 'scheduled' => 'is-warn', 'needs_review' => 'is-bad', 'cancelled' => ''];
@endphp
@include('aFina::manager.partials.advice-notice')
<p class="af-note">{{ $ui->t('ui_set_intro') }}</p>
@if($data['forbidden'] ?? false)
    <p class="af-muted">{{ $ui->t('ui_set_manage_only') }}</p>
@endif
@if(($data['failure'] ?? null) !== null)
    @php($problem = $ui->failure($data['failure']))
    <div class="af-alert af-error" role="alert"><strong>{{ $problem['title'] }}</strong> {{ $problem['detail'] }}</div>
@endif

@if($preview !== null)
    @include('aFina::manager.partials.setting-preview')
@endif

@if($detail !== null)
    @php($c = $detail['change'])
    <section class="af-card">
        <h2>{{ $ui->t('ui_set_change', ['id' => $c['id']]) }} <span class="af-badge {{ $badge[$c['status']] ?? '' }}">{{ $ui->t('ui_set_status_' . $c['status']) }}</span></h2>
        <p class="af-small af-muted">
            {{ $ui->t('ui_set_origin_' . $c['origin']) }} · {{ $c['actor'] ?? $ui->t('ui_set_actor_unknown') }} · {{ $ui->time($c['applied_at'] ?? $c['decided_at']) }}
            @if($c['effective_on'])· {{ $ui->t('ui_set_start_day') }}: {{ $c['effective_on'] }} ({{ $c['time_zone'] }})@endif
            @if($c['reverts'])· {{ $ui->t('ui_set_reverts', ['id' => $c['reverts']]) }}@endif
        </p>
        @if($c['reason'] !== null)<p>{{ $c['reason'] }}</p>@endif
        @if($c['message'] !== null)<p class="af-small">{{ $c['message'] }}</p>@endif
        @if($c['closed_by'] !== null)<p class="af-small af-muted">{{ $ui->t('ui_set_closed', ['by' => $c['closed_by'], 'time' => $ui->time($c['closed_at'])]) }}@if($c['closed_reason'] !== null): {{ $c['closed_reason'] }}@endif</p>@endif
        @foreach($c['proposal'] as $item)
            <h3>{{ $item['label'] }}</h3>
            @include('aFina::manager.partials.setting-diff', ['diff' => $item['diff']])
        @endforeach
        @if($c['revisions'] !== [])
            <h3>{{ $ui->t('ui_set_versions') }}</h3>
            @foreach($c['revisions'] as $v)
                <h4>{{ $v['label'] }} <span class="af-small af-muted">#{{ $v['revision'] }} · {{ $ui->time($v['in_force_at']) }}@if(!$v['time_known']) ({{ $ui->t('ui_set_time_found') }})@endif</span></h4>
                @include('aFina::manager.partials.setting-diff', ['diff' => $v['diff'] ?? []])
            @endforeach
        @endif
        @if($c['impact'] !== [])
            <h3>{{ $ui->t('ui_set_impact') }}</h3>
            {{-- Kept with the change, one entry per setting that changed. --}}
            @foreach($c['impact'] as $entry)
                @if(count($c['impact']) > 1)<p class="af-small af-muted"><code>{{ $entry['setting']['kind'] }}</code></p>@endif
                @include('aFina::manager.partials.setting-impact', ['impact' => $entry['impact']])
            @endforeach
        @endif
        @if($canManage && $c['status'] === 'applied' && $c['origin'] !== 'baseline')
            <form class="af-form" method="post" action="{{ $ui->action('settings/preview') }}">
                @include('aFina::manager.partials.form')
                <input type="hidden" name="form" value="revert">
                <input type="hidden" name="change" value="{{ $c['id'] }}">
                <p class="af-small">{{ $ui->t('ui_set_revert_hint') }}</p>
                @include('aFina::manager.partials.setting-date')
                <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_set_revert') }}</button>
            </form>
        @endif
        <p><a href="{{ $ui->url(['tab' => 'settings']) }}">{{ $ui->t('ui_set_all_changes') }}</a></p>
    </section>
@endif

@if($overview !== null)
    @if(!$overview['installed'])
        <p class="af-muted">{{ $ui->t('ui_set_not_installed') }}</p>
    @else
        @if(($told = $overview['agent_notice'] ?? null) !== null && $preview === null && $detail === null)
            <section class="af-card">
                <h2>{{ $ui->t('ui_agent_notice_title') }}</h2>
                <p class="af-small">{{ $ui->t('ui_agent_notice_hint') }}</p>
                @if(!$told['valid'])<p class="af-small af-warn">{{ $ui->t('ui_agent_notice_bad') }}</p>@endif
                @if($told['file'] !== null)
                    <p>{{ $told['address'] }}</p>
                    <p class="af-small af-muted">{{ $ui->t('ui_agent_notice_file', ['option' => $told['file']]) }}</p>
                @else
                    <form class="af-form" method="post" action="{{ $ui->action('settings/preview') }}">
                        @include('aFina::manager.partials.form')
                        <input type="hidden" name="form" value="agent_notice">
                        <label>{{ $ui->t('ui_agent_notice_address') }}<input type="email" name="value" maxlength="254" value="{{ ($old['form'] ?? 'agent_notice') === 'agent_notice' ? $old['value'] ?? $told['address'] : $told['address'] }}"></label>
                        <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_set_review') }}</button>
                    </form>
                @endif
            </section>
        @endif

        @if(($business = $overview['business_zone'] ?? null) !== null && $preview === null && $detail === null)
            <section class="af-card">
                <h2>{{ $ui->t('ui_business_zone_title') }}</h2>
                <p class="af-small">{{ $ui->t('ui_business_zone_hint') }}</p>
                @if(!$business['isSet'])<p class="af-small af-warn">{{ $ui->t('ui_business_zone_unset', ['zone' => $business['zone']]) }}</p>@endif
                <form class="af-form" method="post" action="{{ $ui->action('settings/preview') }}">
                    @include('aFina::manager.partials.form')
                    <input type="hidden" name="form" value="business_zone">
                    <label>{{ $ui->t('ui_business_zone_field') }}@include('aFina::manager.partials.time-zone-select', ['name' => 'value', 'value' => ($old['form'] ?? '') === 'business_zone' ? $old['value'] ?? '' : ($business['isSet'] ? $business['zone'] : '')])</label>
                    <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_set_review') }}</button>
                </form>
            </section>
        @endif

        <h2>{{ $ui->t('ui_set_planned') }}</h2>
        @if($overview['planned'] === [])
            <p class="af-muted">{{ $ui->t('ui_set_planned_none') }}</p>
        @else
            <div class="af-wrap"><table class="af-table">
                <thead><tr><th>#</th><th>{{ $ui->t('ui_set_start_day') }}</th><th>{{ $ui->t('ui_set_status') }}</th><th>{{ $ui->t('ui_set_settings') }}</th><th>{{ $ui->t('ui_set_actor') }}</th><th></th></tr></thead>
                <tbody>
                @foreach($overview['planned'] as $c)
                    <tr>
                        <td><a href="{{ $ui->url(['tab' => 'settings', 'change' => $c['id']]) }}">{{ $c['id'] }}</a></td>
                        <td>{{ $c['effective_on'] }}<div class="af-small af-muted">{{ $c['time_zone'] }}</div></td>
                        <td><span class="af-badge {{ $badge[$c['status']] ?? '' }}">{{ $ui->t('ui_set_status_' . $c['status']) }}</span>@if($c['message'] !== null)<div class="af-small">{{ $c['message'] }}</div>@endif</td>
                        <td>{{ implode(', ', $c['settings']) }}</td>
                        <td>{{ $c['actor'] ?? $ui->t('ui_set_actor_unknown') }}@if($c['reason'] !== null)<div class="af-small af-muted">{{ $c['reason'] }}</div>@endif</td>
                        <td>
                            @if($canManage)
                                <details class="af-act"><summary>{{ $ui->t('ui_set_cancel') }}</summary>
                                    <form class="af-form" method="post" action="{{ $ui->action('settings/cancel') }}">
                                        @include('aFina::manager.partials.form')
                                        <input type="hidden" name="change" value="{{ $c['id'] }}">
                                        <p class="af-small">{{ $ui->t('ui_set_cancel_hint') }}</p>
                                        <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                                        <button type="submit" class="af-btn is-danger">{{ $ui->t('ui_set_cancel') }}</button>
                                    </form>
                                </details>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif

        <h2>{{ $ui->t('ui_set_history') }}</h2>
        @if($overview['changes'] === [])
            <p class="af-muted">{{ $ui->t('ui_set_history_none') }}</p>
        @else
            <div class="af-wrap"><table class="af-table">
                <thead><tr><th>#</th><th>{{ $ui->t('ui_set_when') }}</th><th>{{ $ui->t('ui_set_origin') }}</th><th>{{ $ui->t('ui_set_status') }}</th><th>{{ $ui->t('ui_set_settings') }}</th><th>{{ $ui->t('ui_set_actor') }}</th></tr></thead>
                <tbody>
                @foreach($overview['changes'] as $c)
                    <tr>
                        <td><a href="{{ $ui->url(['tab' => 'settings', 'change' => $c['id']]) }}">{{ $c['id'] }}</a></td>
                        <td>{{ $ui->time($c['applied_at'] ?? $c['decided_at']) }}</td>
                        <td>{{ $ui->t('ui_set_origin_' . $c['origin']) }}@if($c['reverts'])<div class="af-small af-muted">{{ $ui->t('ui_set_reverts', ['id' => $c['reverts']]) }}</div>@endif</td>
                        <td><span class="af-badge {{ $badge[$c['status']] ?? '' }}">{{ $ui->t('ui_set_status_' . $c['status']) }}</span></td>
                        <td>{{ implode(', ', $c['settings']) }}</td>
                        <td>{{ $c['actor'] ?? $ui->t('ui_set_actor_unknown') }}@if($c['reason'] !== null)<div class="af-small af-muted">{{ $c['reason'] }}</div>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            @if($overview['next_before'] !== null)
                <nav class="af-pager"><a href="{{ $ui->url(['tab' => 'settings', 'before' => $overview['next_before']]) }}">{{ $ui->t('ui_next') }}</a></nav>
            @endif
        @endif
    @endif
@endif
