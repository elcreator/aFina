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

    @if($canCapture ?? false)
        @php
            // Sent once without confirm: only that refusal brings the values back to confirm; any other one to correct them.
            $report = isset($old['remote_id']) ? $old : [];
            $confirming = $report !== [] && ($failure ?? null) instanceof \Elcreator\aFina\Admin\AdminFailure
                && array_key_exists('confirm', $failure->extra['errors'] ?? []);
            $fixed = $confirming ? 'readonly' : '';
        @endphp
        <details class="af-card af-act" style="margin-bottom:.75rem" @if($report !== []) open @endif>
            <summary>{{ $ui->t('ui_external_money_report') }}</summary>
            <form class="af-form" method="post" action="{{ $ui->action('payments/external-money/report') }}">
                @include('aFina::manager.partials.form')
                <p class="af-small">{{ $ui->t('ui_external_money_report_hint') }}</p>
                <label>{{ $ui->t('ui_external_money_connection') }}<input type="text" name="connection" maxlength="64" value="{{ $report['connection'] ?? '' }}" {{ $fixed }}></label>
                <label>{{ $ui->t('ui_external_money_service') }}<input type="text" name="service" maxlength="56" placeholder="efaktura.sk" value="{{ $report['service'] ?? '' }}" {{ $fixed }}></label>
                <label>{{ $ui->t('ui_external_money_organization') }}<input type="text" name="organization" maxlength="191" value="{{ $report['organization'] ?? '' }}" {{ $fixed }}></label>
                <label>{{ $ui->t('ui_external_money_kind') }}
                    <select name="kind" required>
                        @foreach(['payment', 'credit', 'write_off'] as $kind)
                            <option value="{{ $kind }}" @selected(($report['kind'] ?? 'payment') === $kind) @disabled($confirming && ($report['kind'] ?? '') !== $kind)>{{ $ui->t('ui_external_money_kind_' . $kind) }}</option>
                        @endforeach
                    </select>
                </label>
                <label>{{ $ui->t('ui_external_money_remote_id') }}<input type="text" name="remote_id" required maxlength="191" value="{{ $report['remote_id'] ?? '' }}" {{ $fixed }}></label>
                <label>{{ $ui->t('ui_amount') }}<input type="text" name="amount" required maxlength="24" inputmode="decimal" placeholder="50.00" value="{{ $report['amount'] ?? '' }}" {{ $fixed }}></label>
                <label>{{ $ui->t('ui_external_money_currency') }}
                    <select name="currency" required>
                        <option value=""></option>
                        @foreach(\Elcreator\aFina\Events\CurrencyTable::names($ui->locale()) as $code => $text)
                            <option value="{{ $code }}" @selected(strtoupper($report['currency'] ?? '') === $code) @disabled($confirming && strtoupper($report['currency'] ?? '') !== $code)>{{ $text }}</option>
                        @endforeach
                    </select>
                </label>
                <label>{{ $ui->t('ui_external_money_day') }}<input type="date" name="occurred_on" required value="{{ $report['occurred_on'] ?? '' }}"></label>
                <label>{{ $ui->t('ui_external_money_evidence') }}<input type="text" name="evidence" required maxlength="191" value="{{ $report['evidence'] ?? '' }}"></label>
                <label>{{ $ui->t('ui_external_money_reference') }}<input type="text" name="reference" maxlength="191" value="{{ $report['reference'] ?? '' }}"></label>
                <label>{{ $ui->t('ui_order') }}<input type="text" name="order" required maxlength="64" value="{{ $report['order'] ?? '' }}" {{ $fixed }}></label>
                <label>{{ $ui->t('ui_reason_optional') }}<input type="text" name="reason" maxlength="500" value="{{ $report['reason'] ?? '' }}"></label>
                @if($confirming)
                    <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_external_money_report_confirm', ['amount' => $report['amount'], 'currency' => strtoupper($report['currency'] ?? ''), 'order' => $report['order']]) }}</label>
                    <a href="{{ $ui->url(['tab' => 'payments']) }}">{{ $ui->t('ui_external_money_report_change') }}</a>
                @endif
                <button type="submit" class="af-btn">{{ $ui->t($confirming ? 'ui_external_money_report_send' : 'ui_external_money_report_check') }}</button>
            </form>
        </details>
    @endif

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
                        <td class="af-small">{{ $ui->time($r['quarantined_at']) }}@if(($r['zone'] ?? null) !== null)<br><span class="af-muted">{{ $r['zone'] }}</span>@endif</td>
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

    @if(($requests = $data['requests'] ?? null) !== null && ($requests['refund_requests'] !== [] || isset($filters['request_status']) || isset($filters['request_page'])))
        <section class="af-card" style="margin-bottom:.75rem">
            <h3>{{ $ui->t('ui_refund_requests') }}
                @if($requests['waiting']['count'] > 0)<span class="af-badge is-warn">{{ $requests['waiting']['count'] }}</span>@endif
                @if($requests['waiting']['old'] > 0)<span class="af-badge is-bad">{{ $ui->t('ui_refund_requests_old', ['n' => $requests['waiting']['old']]) }}</span>@endif
            </h3>
            <p class="af-small af-muted">{{ $ui->t('ui_refund_requests_intro', ['days' => $requests['old_after_days']]) }}</p>
            <form class="af-filters" method="get" action="{{ $ui->moduleUrl }}">
                <input type="hidden" name="tab" value="payments">
                <label>{{ $ui->t('ui_status') }}
                    <select name="request_status"><option value="">{{ $ui->t('ui_all') }}</option>
                        @foreach(['requested', 'approved', 'refunded', 'failed', 'rejected', 'cancelled'] as $status)<option value="{{ $status }}" @selected(($filters['request_status'] ?? '') === $status)>{{ $ui->t('ui_refund_request_' . $status) }}</option>@endforeach
                    </select>
                </label>
                <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_filter') }}</button>
            </form>
            <table class="af-table">
                <thead><tr><th>{{ $ui->t('ui_time') }}</th><th>{{ $ui->t('ui_amount') }}</th><th>{{ $ui->t('ui_refund_request_reason') }}</th><th>{{ $ui->t('ui_status') }}</th><th>{{ $ui->t('ui_order') }}</th><th></th></tr></thead>
                <tbody>
                @foreach($requests['refund_requests'] as $q)
                    <tr>
                        <td class="af-small">{{ $ui->time($q['created_at']) }}
                            @if($q['age_seconds'] !== null)<br><span class="af-badge {{ $q['old'] ? 'is-bad' : '' }}" title="{{ $q['old'] ? $ui->t('ui_refund_request_old_hint') : '' }}">{{ $ui->age($q['age_seconds']) }}</span>@endif</td>
                        <td class="num">{{ $ui->money($q['amount_minor'], $q['currency']) }}@if($q['full']) <span class="af-small af-muted">{{ $ui->t('ui_refund_request_full') }}</span>@endif
                            @if($q['approved_minor'] !== null && $q['approved_minor'] !== $q['amount_minor'])<br><span class="af-small">{{ $ui->t('ui_refund_request_approved_amount', ['amount' => $ui->money($q['approved_minor'], $q['currency'])]) }}</span>@endif</td>
                        <td>{{ $ui->t('ui_refund_reason_' . $q['reason_code']) }}
                            <br><span class="af-small af-muted">{{ $ui->t('ui_refund_requester_' . $q['requested_by']) }} · {{ $q['source'] }}</span>
                            @if($q['note'] !== '')<br><span class="af-small">{{ $q['note'] }}</span>@endif
                            @foreach($q['evidence'] as $name => $value)<br><span class="af-small af-muted">{{ $name }}: <code>{{ is_bool($value) ? ($value ? 'true' : 'false') : $value }}</code></span>@endforeach</td>
                        <td><span class="af-badge {{ ['refunded' => 'is-ok', 'failed' => 'is-bad', 'requested' => 'is-warn'][$q['status']] ?? '' }}">{{ $ui->t('ui_refund_request_' . $q['status']) }}</span>
                            @if($q['error'])<br><code class="af-small">{{ $q['error'] }}</code>@endif
                            @if($q['decided_by'])<br><span class="af-small af-muted">{{ $q['decided_by'] }} · {{ $ui->time($q['decided_at']) }}</span>@endif
                            @if($q['decision_reason'] !== '')<br><span class="af-small">{{ $q['decision_reason'] }}</span>@endif</td>
                        <td>@if($q['order'])<a href="{{ $ui->url(['tab' => 'payments', 'order' => $q['order']['id']]) }}">{{ $q['order']['id'] }}</a>@endif
                            <br><span class="af-small af-muted">{{ $q['provider'] }} · {{ $q['environment'] }}</span></td>
                        <td>
                            @if($canRefund && $q['status'] === 'requested')
                                <details class="af-act"><summary>{{ $ui->t('ui_refund_request_approve') }}</summary>
                                    <form class="af-form" method="post" action="{{ $ui->action('payments/refund-requests/approve') }}">
                                        @include('aFina::manager.partials.form')
                                        <input type="hidden" name="request" value="{{ $q['id'] }}">
                                        <label>{{ $ui->t('ui_refund_request_amount_minor') }}<input type="number" name="amount_minor" min="1" max="{{ $q['amount_minor'] }}" value="{{ $q['amount_minor'] }}" required></label>
                                        <label>{{ $ui->t('ui_reason') }} ({{ $ui->t('ui_optional') }})<input type="text" name="reason" maxlength="500"></label>
                                        <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_refund_request_confirm', ['currency' => $q['currency']]) }}</label>
                                        <button type="submit" class="af-btn">{{ $ui->t('ui_refund_request_approve') }}</button>
                                    </form>
                                </details>
                                <details class="af-act"><summary>{{ $ui->t('ui_refund_request_reject') }}</summary>
                                    <form class="af-form" method="post" action="{{ $ui->action('payments/refund-requests/reject') }}">
                                        @include('aFina::manager.partials.form')
                                        <input type="hidden" name="request" value="{{ $q['id'] }}">
                                        <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                                        <input type="hidden" name="confirm" value="1">
                                        <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_refund_request_reject') }}</button>
                                    </form>
                                </details>
                            @elseif($canRefund && $q['status'] === 'approved' && $q['refund'] === null)
                                {{-- An approval whose call died before the refund was reserved: approving again replays the stored decision under the same key. --}}
                                <details class="af-act"><summary>{{ $ui->t('ui_refund_request_retry') }}</summary>
                                    <form class="af-form" method="post" action="{{ $ui->action('payments/refund-requests/approve') }}">
                                        @include('aFina::manager.partials.form')
                                        <input type="hidden" name="request" value="{{ $q['id'] }}">
                                        <p class="af-small">{{ $ui->t('ui_refund_request_retry_hint') }}</p>
                                        <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_refund_request_confirm', ['currency' => $q['currency']]) }}</label>
                                        <button type="submit" class="af-btn">{{ $ui->t('ui_refund_request_retry') }}</button>
                                    </form>
                                </details>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            @if($requests['has_more'])<p class="af-small af-muted">{{ $ui->t('ui_refund_requests_more', ['shown' => count($requests['refund_requests']), 'total' => $requests['total']]) }}</p>@endif
            @include('aFina::manager.partials.pager', ['page' => $requests['page'], 'more' => $requests['has_more'], 'param' => 'request_page'])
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
                    · {{ $ui->time($p['created_at']) }}@if(($p['zone'] ?? null) !== null) ({{ $p['zone'] }})@endif
                    @if($p['remote_payment_id']) · {{ $ui->t('ui_remote_id') }} <code>{{ $p['remote_payment_id'] }}</code>@endif
                </p>
                @if($p['late_capture'] ?? null)
                    @php $late = $p['late_capture']; @endphp
                    <p class="af-small">
                        <span class="af-badge {{ $late['open'] ? 'is-bad' : '' }}">{{ $ui->t($late['replaced'] ? 'ui_late_capture_replaced' : 'ui_late_capture_failed') }}</span>
                        @if($late['failure_outcome']) <code>{{ $late['failure_outcome'] }}</code>@endif · {{ $ui->time($late['at']) }}
                        @if($late['open'])
                            · <a href="{{ $ui->url(['tab' => 'reviews', 'source' => 'late_capture']) }}">{{ $ui->t('ui_late_capture_review') }}</a>
                        @elseif($late['review'])
                            · {{ $ui->t('ui_late_capture_reviewed', ['decision' => $late['review']['decision'], 'by' => $late['review']['by']]) }}: {{ $late['review']['reason'] }}
                        @endif
                    </p>
                @endif
                @if($p['cancel'] ?? null)
                    <p class="af-small">{{ $ui->t('ui_payment_cancel_requested', ['by' => $p['cancel']['by']]) }} · {{ $ui->time($p['cancel']['at']) }}: {{ $p['cancel']['reason'] }}</p>
                @endif
                @if(($canCapture ?? false) && ($p['can_cancel'] ?? false))
                    <details class="af-act"><summary>{{ $ui->t('ui_payment_cancel') }}</summary>
                        <form class="af-form" method="post" action="{{ $ui->action('payments/cancel') }}">
                            @include('aFina::manager.partials.form')
                            <input type="hidden" name="payment" value="{{ $p['id'] }}">
                            <p class="af-small">{{ $ui->t('ui_payment_cancel_hint') }}</p>
                            <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                            <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_payment_cancel_confirm') }}</label>
                            <button type="submit" class="af-btn">{{ $ui->t('ui_payment_cancel') }}</button>
                        </form>
                    </details>
                @endif
                @if($p['cancel_blocked'] ?? null)
                    <p class="af-small af-muted">{{ $p['cancel_blocked_text'] }}@if($p['payable_until']) {{ $ui->t('ui_payment_payable_until', ['time' => $ui->time($p['payable_until'])]) }}@endif
                        @if($p['look_up_after']) {{ $ui->t('ui_payment_look_up_after', ['time' => $ui->time($p['look_up_after'])]) }}@endif</p>
                @endif
                @if(($canCapture ?? false) && ($p['can_look_up'] ?? false))
                    <details class="af-act"><summary>{{ $ui->t('ui_payment_look_up') }}</summary>
                        <form class="af-form" method="post" action="{{ $ui->action('payments/look-up') }}">
                            @include('aFina::manager.partials.form')
                            <input type="hidden" name="payment" value="{{ $p['id'] }}">
                            <p class="af-small">{{ $ui->t('ui_payment_look_up_hint') }}</p>
                            <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                            <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_payment_look_up_confirm') }}</label>
                            <button type="submit" class="af-btn">{{ $ui->t('ui_payment_look_up') }}</button>
                        </form>
                    </details>
                @endif
                @if(($canCapture ?? false) && ($p['can_check'] ?? false))
                    <form class="af-form" method="post" action="{{ $ui->action('payments/check') }}">
                        @include('aFina::manager.partials.form')
                        <input type="hidden" name="payment" value="{{ $p['id'] }}">
                        <button type="submit" class="af-btn">{{ $ui->t('ui_payment_check') }}</button>
                    </form>
                @endif
                @if($p['poll'] ?? null)
                    <p class="af-small af-muted">{{ $ui->t('ui_poll', ['n' => $p['poll']['attempts']]) }}@if($p['poll']['next_at']) · {{ $ui->t('ui_poll_next') }} {{ $ui->time($p['poll']['next_at']) }}@endif</p>
                @endif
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
                                <td class="af-small">{{ $ui->time($r['created_at']) }}@if(($r['zone'] ?? null) !== null) ({{ $r['zone'] }})@endif</td>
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
