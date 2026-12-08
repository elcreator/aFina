@php
    $list = $data['list'] ?? null;
    // Values of afina_payments.status.
    $statuses = ['created', 'unknown', 'failed', 'pending', 'partially_captured', 'captured'];
@endphp
@if(!($data['finance'] ?? false))
    <p class="af-muted">{{ $ui->t('ui_payments_no_finance') }}</p>
@else
    <form class="af-filters" method="get" action="{{ $ui->moduleUrl }}">
        <input type="hidden" name="tab" value="payments">
        <label>{{ $ui->t('ui_order') }}<input type="text" name="order" value="{{ $filters['order'] ?? '' }}"></label>
        <label>{{ $ui->t('ui_status') }}
            <select name="status"><option value="">{{ $ui->t('ui_all') }}</option>
                @foreach($statuses as $status)<option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ $status }}</option>@endforeach
            </select>
        </label>
        <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_filter') }}</button>
        <a href="{{ $ui->url(['tab' => 'payments']) }}">{{ $ui->t('ui_reset') }}</a>
    </form>
    <p class="af-note">{{ $ui->t('ui_payments_intro') }}</p>

    @if(($data['receipts']['receipts'] ?? []) !== [])
        <section class="af-card" style="margin-bottom:.75rem">
            <h3>{{ $ui->t('ui_receipts_quarantine') }} <span class="af-badge is-bad">{{ $data['receipts']['total'] }}</span></h3>
            <p class="af-small af-muted">{{ $ui->t('ui_receipts_quarantine_intro') }}</p>
            <table class="af-table">
                <thead><tr><th>#</th><th>{{ $ui->t('ui_time') }}</th><th>{{ $ui->t('ui_provider') }}</th><th>{{ $ui->t('ui_event') }}</th><th>{{ $ui->t('ui_receipt_code') }}</th><th>{{ $ui->t('ui_connection') }}</th><th>{{ $ui->t('ui_receipt_replays') }}</th></tr></thead>
                <tbody>
                @foreach($data['receipts']['receipts'] as $r)
                    <tr>
                        <td class="num">{{ $r['id'] }}</td>
                        <td class="af-small">{{ $ui->time($r['quarantined_at']) }}</td>
                        <td>{{ $r['provider'] }} · <span class="af-badge {{ $r['environment'] === 'live' ? 'is-ok' : '' }}">{{ $r['environment'] }}</span></td>
                        <td>{{ $r['event_type'] }}<br><code class="af-small" title="{{ $ui->t('ui_receipt_event_id') }}">{{ $r['provider_event_id'] }}</code></td>
                        <td>@if($r['code'])<code>{{ $r['code'] }}</code>@endif</td>
                        <td><code class="af-small">{{ $r['connection_id'] }}</code></td>
                        <td class="num">{{ $r['replays'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            @if($data['receipts']['has_more'])
                <p class="af-small af-muted">{{ $ui->t('ui_receipts_quarantine_more', ['shown' => count($data['receipts']['receipts']), 'total' => $data['receipts']['total'], 'command' => 'php artisan afina:finance-receipts --list']) }}</p>
            @endif
            <p class="af-small">{{ $ui->t('ui_receipts_quarantine_how', ['replay' => 'php artisan afina:finance-receipts --replay=<id>', 'dismiss' => 'php artisan afina:finance-receipts --dismiss=<id> --reason="..."']) }}</p>
        </section>
    @endif

    @if($list !== null)
        <p class="af-muted">{{ $ui->t('ui_found', ['n' => $list['total']]) }}</p>
        @foreach($list['payments'] as $p)
            <section class="af-card" style="margin-bottom:.75rem">
                <h3>
                    {{ $ui->money($p['amount_minor'], $p['currency']) }} · <span class="af-badge {{ ['captured' => 'is-ok', 'failed' => 'is-bad'][$p['status']] ?? '' }}">{{ $p['status'] }}</span>
                    @if($p['pending_stage'] ?? null)<span class="af-badge is-warn">{{ $ui->t('ui_stage_' . $p['pending_stage']) }}</span>@endif
                    @if($p['order'])
                        · {{ $ui->t('ui_order') }} <a href="{{ $ui->url(['tab' => 'payments', 'order' => $p['order']['id']]) }}">{{ $p['order']['id'] }}</a>
                        <a class="af-small" href="{{ $ui->url(['tab' => 'deliveries', 'order' => $p['order']['id']]) }}">{{ $ui->t('ui_order_deliveries') }}</a>
                        <a class="af-small" href="{{ $ui->url(['tab' => 'documents', 'order' => $p['order']['id']]) }}">{{ $ui->t('ui_order_documents') }}</a>
                    @endif
                </h3>
                <p class="af-small af-muted">
                    {{ $p['provider'] }} · <span class="af-badge {{ $p['environment'] === 'live' ? 'is-ok' : '' }}">{{ $p['environment'] }}</span> · {{ $p['kind'] }}@if($p['method'] !== '') · {{ $p['method'] }}@endif
                    · {{ $ui->time($p['created_at']) }}
                    @if($p['remote_payment_id']) · {{ $ui->t('ui_remote_id') }} <code>{{ $p['remote_payment_id'] }}</code>@endif
                </p>
                @if($p['failure'])
                    <p class="af-small">{{ $ui->t('ui_failure') }}: <code>{{ $p['failure']['reason'] }}</code> ({{ $p['failure']['source'] }})@if($p['failure']['at']) · {{ $ui->time($p['failure']['at']) }}@endif</p>
                @endif
                <p class="af-small">
                    {{ $ui->t('ui_authorized') }} {{ $ui->money($p['authorized_minor'], $p['currency']) }} ·
                    {{ $ui->t('ui_captured') }} {{ $ui->money($p['captured_minor'], $p['currency']) }} ·
                    {{ $ui->t('ui_refunded') }} {{ $ui->money($p['refunded_minor'], $p['currency']) }}
                    @if($p['disputed_minor'] > 0) · {{ $ui->t('ui_disputed') }} {{ $ui->money($p['disputed_minor'], $p['currency']) }}@endif
                </p>
                @if($p['facts'] !== [])
                    <table class="af-table">
                        <thead><tr><th>{{ $ui->t('ui_time') }}</th><th>{{ $ui->t('ui_fact') }}</th><th>{{ $ui->t('ui_amount') }}</th><th>{{ $ui->t('ui_effect') }}</th><th>{{ $ui->t('ui_event') }}</th></tr></thead>
                        <tbody>
                        @foreach($p['facts'] as $f)
                            <tr><td class="af-small">{{ $ui->time($f['occurred_at']) }}</td><td>{{ $f['type'] }}</td><td class="num">{{ $ui->money($f['amount_minor'], $f['currency']) }}</td><td>{{ $f['effect'] }}</td><td>@if($f['event_id'])<code class="af-small">{{ $f['event_id'] }}</code>@endif</td></tr>
                        @endforeach
                        </tbody>
                    </table>
                @endif
                @if(($p['refunds'] ?? []) !== [])
                    <h3>{{ $ui->t('ui_refunds') }}</h3>
                    <table class="af-table">
                        <thead><tr><th>{{ $ui->t('ui_time') }}</th><th>{{ $ui->t('ui_amount') }}</th><th>{{ $ui->t('ui_status') }}</th><th>{{ $ui->t('ui_refund_provider_id') }}</th></tr></thead>
                        <tbody>
                        @foreach($p['refunds'] as $r)
                            <tr>
                                <td class="af-small">{{ $ui->time($r['created_at']) }}</td>
                                <td class="num">{{ $ui->money($r['amount_minor'], $r['currency']) }}</td>
                                <td><span class="af-badge {{ ['confirmed' => 'is-ok', 'failed' => 'is-bad', 'unknown' => 'is-warn'][$r['status']] ?? '' }}">{{ $ui->t('ui_refund_' . $r['status']) }}</span>
                                    @if($r['source'] === 'provider') <span class="af-small af-muted">{{ $ui->t('ui_refund_from_provider') }}</span>@endif
                                    @if($r['error']) <code class="af-small">{{ $r['error'] }}</code>@endif
                                    @if($hint = ['refund_recorded_elsewhere' => 'ui_refund_recorded_elsewhere', 'provider_pending_expired' => 'ui_refund_provider_pending_expired'][$r['error']] ?? null) <span class="af-small af-muted">{{ $ui->t($hint) }}</span>@endif
                                    @if($r['next_check_at'] ?? null) <span class="af-small af-muted">{{ $ui->t('ui_refund_next_check', ['time' => $ui->time($r['next_check_at'])]) }}</span>@endif</td>
                                <td>@if($r['provider_refund_id'])<code class="af-small">{{ $r['provider_refund_id'] }}</code>@endif</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                @endif
                @if($p['references'] !== [])
                    <h3>{{ $ui->t('ui_references') }}</h3>
                    <table class="af-table">
                        <thead><tr><th>{{ $ui->t('ui_provider') }}</th><th>{{ $ui->t('ui_environment') }}</th><th>{{ $ui->t('ui_entity') }}</th><th>{{ $ui->t('ui_external_id') }}</th></tr></thead>
                        <tbody>
                        @foreach($p['references'] as $r)
                            <tr><td>{{ $r['provider'] }}</td><td>{{ $r['environment'] }}</td><td>{{ $r['entity_type'] }}@if($r['role'] !== '') ({{ $r['role'] }})@endif</td><td><code>{{ $r['external_id'] }}</code></td></tr>
                        @endforeach
                        </tbody>
                    </table>
                @endif
            </section>
        @endforeach
        @include('aFina::manager.partials.pager', ['page' => $list['page'], 'more' => $list['has_more']])
    @endif
@endif
