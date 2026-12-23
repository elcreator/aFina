{{-- The corrections of one document ($d) and what is still owed around them; the forms only for a manager with afina_refund. --}}
@php
    $c = $d['corrections'];
    $dutyTone = ['review' => 'is-bad'];
    $statusTone = ['issued' => 'is-ok', 'pending' => 'is-warn', 'settled' => 'is-ok', 'void' => 'is-bad'];
    $named = static fn (?string $id): string => $id === null ? '' : ($c['numbers'][$id]['number'] ?? $id);
@endphp
<details open><summary class="af-small">{{ $ui->t('ui_corrections') }}</summary>
    <p class="af-small af-muted">{{ $ui->t('ui_corrections_note') }}
        {{ $ui->t('ui_corrections_left') }}: {{ $c['remaining_minor'] === null || $c['currency'] === null ? $ui->t('ui_corrections_unknown') : $ui->money($c['remaining_minor'], $c['currency']) }}@if($c['closed']) ({{ $ui->t('ui_corrections_closed') }})@endif</p>
    @foreach($c['duties'] as $duty)
        <p class="af-small"><span class="af-badge {{ $dutyTone[$duty['kind']] ?? 'is-warn' }}">{{ $ui->t('ui_correction_duty_' . $duty['kind']) }}</span>
            {{ $duty['amountMinor'] === null || $duty['currency'] === null ? $ui->t('ui_corrections_unknown') : $ui->money($duty['amountMinor'], $duty['currency']) }}
            @if($duty['code'] !== null) · <code>{{ $duty['code'] }}</code>@endif
            @if($duty['documentId'] !== null) · {{ $ui->t('ui_document_number') }} <code>{{ $named($duty['documentId']) }}</code>@endif
            @if($duty['externalId'] !== null) · <code>{{ $duty['externalId'] }}</code>@endif
            @if($duty['refundId'] !== null) · {{ $ui->t('ui_correction_refund') }} <code>{{ $duty['refundId'] }}</code>@endif</p>
    @endforeach
    @if($c['corrections'] !== [])
        <table class="af-table">
            <thead><tr><th>{{ $ui->t('ui_correction') }}</th><th>{{ $ui->t('ui_status') }}</th><th class="num">{{ $ui->t('ui_amount') }}</th><th>{{ $ui->t('ui_correction_settlements') }}</th><th></th></tr></thead>
            <tbody>
            @foreach($c['corrections'] as $r)
                @php
                    $options = $canRefund ? $r['options'] : null;
                    $settle = $options['settle'] ?? null;
                    $was = ($failure ?? null) !== null && ($old['correction'] ?? '') === $r['id'] ? $old : [];
                @endphp
                <tr id="correction-{{ $r['id'] }}">
                    <td>{{ $ui->t('ui_correction_relation_' . $r['relation']) }} · {{ $ui->t('ui_correction_direction_' . $r['direction']) }}
                        @if($r['in_place'])<br><span class="af-small">{{ $ui->t('ui_correction_in_place') }}</span>@elseif($r['document_id'] !== null)<br><code>{{ $named($r['document_id']) }}</code>@endif
                        <br><span class="af-small af-muted">{{ $r['source'] }} <code>{{ $r['key'] }}</code>@if($r['issued_on'] !== null) · {{ $r['issued_on'] }}@endif</span></td>
                    <td><span class="af-badge {{ $statusTone[$r['status']] ?? '' }}">{{ $ui->t('ui_correction_status_' . $r['status']) }}</span> <span class="af-small">{{ $ui->t('ui_correction_route_' . $r['route']) }}</span>
                        @if($r['blocked_code'] !== null)<br><span class="af-small">{{ $ui->t('ui_correction_blocked') }}: <code>{{ $r['blocked_code'] }}</code></span>@endif
                        @if($r['reason_code'] !== null)<br><code class="af-small">{{ $r['reason_code'] }}</code>@endif
                        @if($r['evidence'] ?? null)<br><span class="af-small">{{ $r['evidence'] }}</span>@endif
                        @if($r['actor'] ?? null)<br><span class="af-small af-muted">{{ $r['actor'] }}</span>@endif</td>
                    <td class="num">{{ $ui->money($r['net_minor'], $r['currency']) }}</td>
                    <td class="af-small">
                        @foreach($r['settlements'] as $s)
                            <div>{{ $ui->t('ui_settlement_' . $s['kind']) }} {{ $ui->money($s['amount_minor'], $s['currency']) }} <span class="af-badge {{ $statusTone[$s['status']] ?? '' }}">{{ $ui->t('ui_settlement_status_' . $s['status']) }}</span>@if($s['settled_on'] !== null) {{ $s['settled_on'] }}@endif
                                @if($s['ref'] !== null)<code>{{ $s['ref'] }}</code>@endif @if(($s['evidence'] ?? null) !== null && $s['evidence'] !== $s['ref']){{ $s['evidence'] }}@endif @if($s['actor'] ?? null)<span class="af-muted">{{ $s['actor'] }}</span>@endif</div>
                        @endforeach
                        @foreach($r['decisions'] as $x)
                            <div class="af-muted">{{ $ui->time($x['at']) }} · {{ $ui->t('ui_correction_decision_' . $x['action']) }} {{ $ui->money($x['amount_minor'], $x['currency']) }}@if($x['reason_code'] !== null) · {{ $ui->t('ui_correction_reason_' . $x['reason_code']) }}@endif @if($x['actor'] ?? null) · {{ $x['actor'] }}@endif @if($x['note'] ?? null) · {{ $x['note'] }}@endif</div>
                        @endforeach
                    </td>
                    <td>
                        @if($settle !== null)
                            @if($settle['refunds'] !== [])
                                <details class="af-act"><summary>{{ $ui->t('ui_correction_settle_refund') }}</summary>
                                    <form class="af-form" method="post" action="{{ $ui->action('documents/corrections/settle') }}">
                                        @include('aFina::manager.partials.correction-fields', ['with' => 'refund'])
                                        <label>{{ $ui->t('ui_correction_refund') }}
                                            <select name="refund" required>@foreach($settle['refunds'] as $f)<option value="{{ $f['id'] }}">{{ $ui->t('ui_correction_refund_option', ['at' => $f['created_at'] === null ? '' : $ui->time($f['created_at']), 'amount' => $ui->money($f['amount_minor'], $f['currency']), 'settles' => $ui->money($f['settles_minor'], $f['currency']), 'id' => substr($f['id'], 0, 8)]) }}</option>@endforeach</select></label>
                                        @include('aFina::manager.partials.correction-confirm', ['text' => $ui->t('ui_correction_settle_refund_confirm', ['amount' => $ui->money($settle['outstanding_minor'], $r['currency'])]), 'button' => 'ui_correction_settle'])
                                    </form>
                                </details>
                            @endif
                            <details class="af-act" @if(($was['with'] ?? '') === 'outside') open @endif><summary>{{ $ui->t('ui_correction_settle_outside') }}</summary>
                                <form class="af-form" method="post" action="{{ $ui->action('documents/corrections/settle') }}">
                                    @include('aFina::manager.partials.correction-fields', ['with' => 'outside'])
                                    <label>{{ $ui->t('ui_correction_amount', ['currency' => $r['currency']]) }}<input type="text" name="amount" inputmode="decimal" required maxlength="24" value="{{ $was['amount'] ?? '' }}"></label>
                                    <label>{{ $ui->t('ui_correction_returned_on') }}<input type="date" name="settled_on" required value="{{ $was['settled_on'] ?? '' }}"></label>
                                    <label>{{ $ui->t('ui_correction_evidence') }}<input type="text" name="evidence" required maxlength="191" value="{{ ($was['with'] ?? '') === 'outside' ? $was['evidence'] ?? '' : '' }}"></label>
                                    @include('aFina::manager.partials.correction-confirm', ['text' => $ui->t('ui_correction_settle_outside_confirm', ['amount' => $ui->money($settle['outstanding_minor'], $r['currency'])]), 'button' => 'ui_correction_settle'])
                                </form>
                            </details>
                            @if(($settle['applies_minor'] ?? 0) > 0)
                                <details class="af-act"><summary>{{ $ui->t('ui_correction_settle_applied') }}</summary>
                                    <form class="af-form" method="post" action="{{ $ui->action('documents/corrections/settle') }}">
                                        @include('aFina::manager.partials.correction-fields', ['with' => 'applied'])
                                        @include('aFina::manager.partials.correction-confirm', ['text' => $ui->t('ui_correction_settle_applied_confirm', ['amount' => $ui->money($settle['applies_minor'], $r['currency'])]), 'button' => 'ui_correction_settle'])
                                    </form>
                                </details>
                            @endif
                        @endif
                        @if(isset($options['record']))
                            <details class="af-act" @if(isset($was['number'])) open @endif><summary>{{ $ui->t('ui_correction_record') }}</summary>
                                <form class="af-form" method="post" action="{{ $ui->action('documents/corrections/record') }}">
                                    @include('aFina::manager.partials.correction-fields', ['with' => null])
                                    <p class="af-small">{{ $ui->t($r['blocked_code'] === null ? 'ui_correction_record_unblocked' : 'ui_correction_record_hint') }}
                                        @if($options['record']['documents'] !== []){{ $ui->t('ui_correction_record_known') }}: @foreach($options['record']['documents'] as $known)<code>{{ $known['number'] }}</code> @endforeach @endif</p>
                                    <label>{{ $ui->t('ui_correction_number') }}<input type="text" name="number" required maxlength="191" value="{{ $was['number'] ?? '' }}"></label>
                                    <label>{{ $ui->t('ui_correction_evidence') }}<input type="text" name="evidence" required maxlength="191" value="{{ isset($was['number']) ? $was['evidence'] ?? '' : '' }}"></label>
                                    @include('aFina::manager.partials.correction-confirm', ['text' => $ui->t('ui_correction_record_confirm', ['amount' => $ui->money($r['net_minor'], $r['currency'])]), 'button' => 'ui_correction_record'])
                                </form>
                            </details>
                        @endif
                        @if($options['abandon'] ?? false)
                            <details class="af-act"><summary>{{ $ui->t('ui_correction_abandon') }}</summary>
                                <form class="af-form" method="post" action="{{ $ui->action('documents/corrections/abandon') }}">
                                    @include('aFina::manager.partials.correction-fields', ['with' => null])
                                    <label>{{ $ui->t('ui_reason') }}
                                        <select name="reason_code" required>@foreach(\Elcreator\aFina\Documents\Corrections\CorrectionDecisions::ABANDON_REASONS as $code)<option value="{{ $code }}">{{ $ui->t('ui_correction_reason_' . $code) }}</option>@endforeach</select></label>
                                    @include('aFina::manager.partials.correction-confirm', ['text' => $ui->t('ui_correction_abandon_confirm', ['amount' => $ui->money($r['net_minor'], $r['currency'])]), 'button' => 'ui_correction_abandon'])
                                </form>
                            </details>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</details>
