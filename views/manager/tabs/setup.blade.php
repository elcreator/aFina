{{--
    The setup checks: their last answers, as stored. Opening the tab runs no check. View data: $ui, $canManage, $filters,
    $data['report'] (Admin\SetupAdmin::report()), $data['questions'] (Tabs::setup()).
--}}
@php
    $r = $data['report'] ?? null;
    $badge = ['passed' => 'is-ok', 'attention' => 'is-warn', 'blocked' => 'is-bad', 'unknown' => '', 'inapplicable' => ''];
@endphp
@if($r)
    <p class="af-note">{{ $ui->t('ui_setup_intro') }}</p>
    @include('aFina::manager.partials.advice-notice')

    @if(!$r['installed'])
        <div class="af-alert af-warn" role="alert">{{ $ui->t('ui_setup_not_installed') }}</div>
    @elseif($r['ran_at'] === null)
        <div class="af-alert af-warn" role="alert">{{ $ui->t('ui_setup_never') }}</div>
    @else
        <h2>{{ $ui->t('ui_setup_technical') }}</h2>
        <p class="af-note">{{ $ui->t('ui_setup_technical_note') }}</p>
        @include('aFina::manager.partials.setup-counts', ['summary' => $r, 'link' => true])
        <p class="af-small af-muted">{{ $ui->t('ui_setup_ran', ['time' => $ui->time($r['ran_at']), 'by' => $r['ran_by']]) }}</p>
        @if($r['stale'])
            <div class="af-alert af-warn" role="status">{{ $ui->t('ui_setup_stale') }}</div>
        @endif
    @endif

    @if($canManage && $r['installed'])
        <form method="post" action="{{ $ui->action('setup/check') }}" class="af-form">
            @include('aFina::manager.partials.form')
            <button type="submit" class="af-btn">{{ $ui->t('ui_setup_check') }}</button>
            <span class="af-small af-muted">{{ $ui->t('ui_setup_check_note') }}</span>
        </form>
    @endif

    @if($r['ran_at'] !== null)
        <form method="get" action="{{ $ui->moduleUrl }}" class="af-filters">
            <input type="hidden" name="tab" value="setup">
            <label>{{ $ui->t('ui_setup_environment') }}
                <select name="environment"><option value="">{{ $ui->t('ui_setup_all') }}</option>
                    @foreach($r['environments'] as $e)<option value="{{ $e }}" @if(($filters['environment'] ?? '') === $e) selected @endif>{{ $e }}</option>@endforeach
                </select></label>
            <label>{{ $ui->t('ui_setup_connection') }}
                <select name="connection"><option value="">{{ $ui->t('ui_setup_all') }}</option>
                    @foreach($r['connections'] as $c)<option value="{{ $c['id'] }}" @if(($filters['connection'] ?? '') === $c['id']) selected @endif>{{ $c['title'] }}</option>@endforeach
                </select></label>
            <label>{{ $ui->t('ui_setup_status') }}
                <select name="status"><option value="">{{ $ui->t('ui_setup_all') }}</option>
                    @foreach(array_keys($r['counts']) as $s)<option value="{{ $s }}" @if(($filters['status'] ?? '') === $s) selected @endif>{{ $ui->t('ui_setup_status_' . $s) }}</option>@endforeach
                </select></label>
            <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_setup_filter') }}</button>
        </form>

        @forelse($r['checks'] as $check)
            <section class="af-panel" data-check="{{ $check['check'] }}" data-status="{{ $check['status'] }}">
                <h3 style="margin-top:0"><span class="af-badge {{ $badge[$check['status']] }}">{{ $ui->t('ui_setup_status_' . $check['status']) }}</span> {{ $check['label'] }}</h3>
                <p class="af-small af-muted">
                    {{ $check['scope']['title'] !== '' ? $check['scope']['title'] . ' · ' : '' }}{{ $check['scope']['environment'] !== '' ? $check['scope']['environment'] : $ui->t('ui_setup_site') }}@if($check['scope']['shop'] !== '') · {{ $check['scope']['shop'] }}@endif @if($check['scope']['entity'] !== '') · {{ $check['scope']['entity'] }}@endif
                </p>
                @if($check['basis'] !== null || $check['status'] !== 'inapplicable')
                    <p class="af-small" data-basis="{{ $check['basis'] ?? 'unstated' }}">{{ $ui->t('ui_setup_basis', ['basis' => $ui->t('ui_setup_basis_' . ($check['basis'] ?? 'unstated'))]) }}</p>
                @endif
                @if($check['stale'] !== null)
                    <p>{{ $ui->t('ui_setup_stale_' . $check['stale'], ['time' => $ui->time($check['ran_at'])]) }}</p>
                @endif
                @if($check['findings'] === [] && $check['note'] !== '')
                    <p>@if($check['stale'] !== null){{ $ui->t('ui_setup_before') }} @endif{{ $check['note'] }}</p>
                @endif
                @foreach($check['findings'] as $f)
                    <div style="margin:.6rem 0" data-finding="{{ $f['code'] }}">
                        <p style="margin:0"><strong>{{ $f['message'] }}</strong>@if($f['status'] !== $check['status']) <span class="af-badge {{ $badge[$f['status']] }}">{{ $ui->t('ui_setup_status_' . $f['status']) }}</span>@endif</p>
                        <ul style="margin:.3rem 0">
                            @if($f['affects'] !== '')<li>{{ $ui->t('ui_setup_affects') }}: {{ $f['affects'] }}</li>@endif
                            <li>{{ $ui->t($f['continues'] === null ? 'ui_setup_continues_unknown' : ($f['continues'] ? 'ui_setup_continues_yes' : 'ui_setup_continues_no')) }}</li>
                            <li>{{ $ui->t('ui_setup_who') }}: {{ $ui->t('ui_setup_who_' . $f['who']) }}</li>
                            @if($f['deadline'] !== null)<li>{{ $ui->t('ui_setup_deadline', ['date' => $f['deadline'], 'source' => $f['deadline_source']]) }}</li>@endif
                            @if($f['action'] !== '' || $f['link'] !== null)
                                <li>{{ $ui->t('ui_setup_next') }}: {{ $f['action'] }}
                                    @if(isset($f['link']['url']))
                                        <a href="{{ $f['link']['url'] }}" target="_blank" rel="noopener noreferrer">{{ $ui->t('ui_setup_open_outside') }}</a>
                                    @elseif($f['link'] !== null)
                                        <a href="{{ $ui->url(['tab' => $f['link']['tab']] + $f['link']['query']) }}{{ $f['link']['fragment'] === '' ? '' : '#' . $f['link']['fragment'] }}">{{ $ui->t('ui_setup_open') }}</a>
                                    @endif
                                </li>
                            @endif
                        </ul>
                        @if($f['guide'] !== null)
                            @include('aFina::manager.partials.setting-help', ['guide' => $f['guide']])
                        @endif
                    </div>
                @endforeach
                @include('aFina::manager.partials.connection-tests', ['tests' => $check['tests'] ?? null])
                <p class="af-small af-muted">
                    {{ $check['evidence_at'] === null ? $ui->t('ui_setup_evidence_local') : $ui->t('ui_setup_evidence', ['time' => $ui->time($check['evidence_at'])]) }}
                    {{ $ui->t('ui_setup_since', ['time' => $ui->time($check['since'])]) }}
                </p>
            </section>
        @empty
            <p class="af-muted">{{ $ui->t('ui_setup_none') }}</p>
        @endforelse
    @endif

    @include('aFina::manager.partials.advice', ['advice' => $r['advice']])
    @includeWhen($data['questions']['installed'], 'aFina::manager.partials.questions', ['q' => $data['questions'], 'connections' => array_column($r['connections'], 'title', 'id')])
@endif
