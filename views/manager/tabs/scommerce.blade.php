@php
    $run = $data['backfill'] ?? null;
    $preview = $data['preview'] ?? null;
    $badge = ['queued' => 'is-warn', 'running' => 'is-warn', 'cancelling' => 'is-warn', 'done' => 'is-ok', 'completed_with_errors' => 'is-bad', 'cancelled' => '', 'failed' => 'is-bad'];
@endphp
@if(!($data['active'] ?? false))
    <p class="af-muted">{{ $ui->t('ui_backfill_inactive') }}</p>
@else
    <h2>{{ $ui->t('ui_backfill_title') }}</h2>
    <p class="af-note">{{ $ui->t('ui_backfill_intro') }}</p>

    @if($run)
        <section class="af-card" style="margin-bottom:.75rem">
            <h3>
                {{ $ui->t($run['active'] ? 'ui_backfill_current' : 'ui_backfill_last') }}
                <span class="af-badge {{ $badge[$run['status']] ?? '' }}">{{ $ui->t('ui_backfill_status_' . $run['status']) }}</span>
            </h3>
            <p>{{ $ui->t('ui_backfill_progress', ['done' => $run['done'], 'total' => $run['total'], 'percent' => $run['percent'], 'published' => $run['published'], 'errors' => $run['errors']]) }}</p>
            <progress max="100" value="{{ $run['percent'] }}">{{ $run['percent'] }}%</progress>
            <p class="af-small af-muted">
                {{ $ui->t('ui_backfill_started_by', ['time' => $ui->time($run['started_at']), 'actor' => $run['started_by']]) }}
                @if($run['reason'] !== '') · {{ $run['reason'] }}@endif
                @if($run['finished_at']) · {{ $ui->t('ui_backfill_finished', ['time' => $ui->time($run['finished_at'])]) }}@endif
                @if($run['cancelled_by']) · {{ $ui->t('ui_backfill_cancelled_by', ['actor' => $run['cancelled_by']]) }}@endif
            </p>
            @if($run['consumers'] !== [])
                <p class="af-small">{{ $ui->t('ui_backfill_consumers') }} {{ implode(', ', $run['consumers']) }}</p>
            @endif
            @if($run['error'])
                <p class="af-small af-muted">{{ $run['error'] }}</p>
            @endif
            @if($run['failed'] !== [] || $run['failed_overflow'] > 0)
                <p class="af-small">{{ $ui->t('ui_backfill_failed_orders') }}
                    @foreach($run['failed'] as $id => $class)<span class="af-badge is-bad" title="{{ $class }}">{{ $id }}</span> @endforeach
                    @if($run['failed_overflow'] > 0) {{ $ui->t('ui_backfill_failed_more', ['n' => $run['failed_overflow']]) }}@endif
                </p>
                @if($canManage && !$run['active'] && $run['failed'] !== [])
                    <form class="af-form" method="post" action="{{ $ui->action('scommerce/backfill/retry-failed') }}">
                        @include('aFina::manager.partials.form')
                        <p class="af-small">{{ $ui->t('ui_backfill_warning') }}</p>
                        <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                        <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_confirm_irreversible') }}</label>
                        <button type="submit" class="af-btn is-danger">{{ $ui->t('ui_backfill_retry_failed', ['n' => count($run['failed'])]) }}</button>
                    </form>
                @endif
            @endif
            @if($run['active'])
                <p class="af-small af-muted">{{ $ui->t('ui_backfill_running_note') }}</p>
                @if($canManage && $run['status'] !== 'cancelling')
                    <form class="af-form" method="post" action="{{ $ui->action('scommerce/backfill/cancel') }}">
                        @include('aFina::manager.partials.form')
                        <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                        <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_backfill_cancel') }}</button>
                    </form>
                @endif
            @endif
        </section>
    @endif

    @if($canManage && !($run['active'] ?? false))
        <h3>{{ $ui->t('ui_backfill_load') }}</h3>
        <form class="af-filters" method="get" action="{{ $ui->moduleUrl }}">
            <input type="hidden" name="tab" value="scommerce">
            <input type="hidden" name="preview" value="1">
            <label>{{ $ui->t('ui_backfill_from') }}<input type="date" name="from" value="{{ $filters['from'] ?? '' }}"></label>
            <label>{{ $ui->t('ui_backfill_to') }}<input type="date" name="to" value="{{ $filters['to'] ?? '' }}"></label>
            <label>{{ $ui->t('ui_backfill_statuses') }}<input type="text" name="status" value="{{ $filters['status'] ?? '' }}" pattern="[0-9, ]*" maxlength="191"></label>
            <label>{{ $ui->t('ui_backfill_ids') }}<input type="text" name="ids" value="{{ $filters['ids'] ?? '' }}" pattern="[0-9, ]*" maxlength="191"></label>
            <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_backfill_count') }}</button>
        </form>
        @if(($data['statuses'] ?? []) !== [])
            <p class="af-small af-muted">{{ $ui->t('ui_backfill_statuses_hint') }}
                @foreach($data['statuses'] as $code => $n)<span class="af-badge">{{ $code }}: {{ $n }}</span> @endforeach
            </p>
        @endif

        @if($data['preview_failure'] ?? null)
            @php($problem = $ui->failure($data['preview_failure']))
            <div class="af-alert af-error" role="alert"><strong>{{ $problem['title'] }}</strong> {{ $problem['detail'] }}</div>
        @elseif($preview)
            <section class="af-card">
                @if($preview['orders'] === 0)
                    <p>{{ $ui->t('ui_backfill_nothing') }}</p>
                @else
                    <p><strong>{{ $ui->t('ui_backfill_preview', ['n' => $preview['orders'], 'id' => $preview['upper_id']]) }}</strong></p>
                    @if($preview['baseline'] === null)
                        <p class="af-small af-muted">{{ $ui->t('ui_backfill_no_baseline') }}</p>
                    @endif
                    @if($preview['consumers'] === [])
                        <p class="af-small">{{ $ui->t('ui_backfill_no_consumers') }}</p>
                    @else
                        <p class="af-small">{{ $ui->t('ui_backfill_consumers') }}
                            @foreach($preview['consumers'] as $c)<span class="af-badge">{{ $c['consumer'] }}@if($c['environment'] !== 'live') ({{ $c['environment'] }})@endif</span> @endforeach
                        </p>
                    @endif
                    <form class="af-form" method="post" action="{{ $ui->action('scommerce/backfill') }}">
                        @include('aFina::manager.partials.form')
                        <input type="hidden" name="from" value="{{ $preview['filter']['from'] ?? '' }}">
                        <input type="hidden" name="to" value="{{ $preview['filter']['to'] ?? '' }}">
                        <input type="hidden" name="status" value="{{ implode(',', $preview['filter']['statuses']) }}">
                        <input type="hidden" name="ids" value="{{ implode(',', $preview['filter']['ids']) }}">
                        <p class="af-small">{{ $ui->t('ui_backfill_warning') }}</p>
                        <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                        <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_confirm_irreversible') }}</label>
                        <button type="submit" class="af-btn is-danger">{{ $ui->t('ui_backfill_start', ['n' => $preview['orders']]) }}</button>
                    </form>
                @endif
            </section>
        @endif
    @endif
@endif
