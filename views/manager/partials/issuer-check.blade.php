{{--
    Who issues for one order and why, and the form that gives it to another service.
    View data: $ui, $check (IssuerAdmin::check()), $name (label of a provider), $canManage, $old.
--}}
@php
    $kind = str_starts_with($check['rule'], 'rule:') ? 'rule' : $check['rule'];
    $assigned = $check['state'] === 'assigned';
    $headline = $assigned && $check['owner'] === 'nobody' ? 'nobody' : $check['state'];
    $others = array_filter($check['services'], fn ($s) => $s['connected'] !== false && $s['provider'] !== $check['owner']);
    $refused = ($old['order'] ?? '') === $check['order'] && !isset($old['action']);
@endphp
<section class="af-panel">
    <h3>{{ $ui->t('ui_issuer_check_title', ['order' => $check['order']]) }}
        @if($check['reference'])<span class="af-muted">{{ $check['reference'] }}</span>@endif
        <span class="af-badge">{{ $check['environment'] }}</span></h3>
    <p><strong>{{ $ui->t('ui_issuer_check_' . $headline, ['provider' => $name($check['owner'])]) }}</strong></p>
    @if($kind !== '' && $headline !== 'nobody')
        <p>{{ $ui->t('ui_issuer_why') }}: {{ $ui->t('ui_issuer_why_' . $kind . ($kind === 'rule' && $assigned ? '_then' : ''), ['n' => substr($check['rule'], 5)]) }}</p>
        @if($check['rule_view'] !== null)
            <div class="af-small">@include('aFina::manager.partials.issuer-match', ['rule' => $check['rule_view']])</div>
        @endif
        @if($check['rules_revision'] !== null)
            <p class="af-small af-muted">{{ $check['rules_revision'] === 0 ? $ui->t('ui_issuer_check_no_rules_version' . ($assigned ? '' : '_expected'))
                : $ui->t('ui_issuer_check_version' . ($assigned ? '' : '_expected'), ['n' => $check['rules_revision']]) }}</p>
        @endif
    @endif
    @if($check['duty'] !== '')<p>{{ $ui->t('ui_issuer_duty') }}: {{ $check['duty'] }}</p>@endif
    @if($check['message'] !== '')<p>{{ $check['message'] }}</p>@endif
    @if($check['code'] !== '')
        <p class="af-small"><code>{{ $check['code'] }}</code> {{ $ui->t('remedy_' . strtolower($check['code'])) }}</p>
    @endif
    @if($check['in_review'])
        <p><a href="{{ $ui->url(['tab' => 'reviews', 'source' => 'document_issuer']) }}">{{ $ui->t('ui_issuer_check_review') }}</a></p>
    @endif
    @if($check['assigned_at'] !== null)
        <p class="af-small af-muted">{{ $ui->t('ui_issuer_decided') }}: {{ $ui->t('ui_issuer_decided_by', ['time' => $ui->time($check['assigned_at']), 'actor' => $check['assigned_by']]) }}
            @if($check['decided_country'])({{ $ui->t('ui_issuer_field_country') }}: {{ $check['decided_country'] }})@endif</p>
    @endif
    <p class="af-small"><strong>{{ $ui->t('ui_issuer_facts') }}.</strong>
        @foreach($check['facts'] as $field => $fact)
            {{ $ui->t('ui_issuer_field_' . $field) }}: {{ $fact === null ? $ui->t('ui_issuer_fact_unknown') : ($field === 'buyer' ? $ui->t('ui_issuer_buyer_' . $fact) : $fact) }}{{ $loop->last ? '' : '; ' }}
        @endforeach
    </p>
    @if($check['decisions'] !== [])
        <h3>{{ $ui->t('ui_issuer_decisions') }}</h3>
        <ul>
            @foreach($check['decisions'] as $d)
                <li>{{ $ui->t('ui_issuer_decision', ['from' => $name($d['from']), 'to' => $name($d['to']), 'time' => $ui->time($d['at']), 'actor' => $d['actor']]) }}{{ $d['reason'] === '' ? '' : ': ' . $d['reason'] }}
                    @if($d['from_rule'] === 'required')
                        <div class="af-small af-warn">{{ $ui->t('ui_issuer_decision_duty', ['provider' => $name($d['from']), 'reason' => $d['from_reason']]) }}</div>
                    @elseif($d['from_reason'] !== '')
                        <div class="af-small af-muted">{{ $d['from_reason'] }}</div>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
    @if($canManage && $assigned)
        <details class="af-act" @if($refused) open @endif><summary>{{ $ui->t('ui_issuer_reassign') }}</summary>
            @if($check['duty'] !== '')
                <div class="af-alert af-error" role="alert">
                    <strong>{{ $ui->t('ui_issuer_reassign_duty', ['provider' => $name($check['owner'])]) }}</strong>
                    <p>{{ $ui->t('ui_issuer_why') }}: {{ $check['duty'] }}</p>
                </div>
            @endif
            <p class="af-small">{{ $ui->t('ui_issuer_reassign_note') }}</p>
            <form class="af-form" method="post" action="{{ $ui->action('issuers/assign') }}">
                @include('aFina::manager.partials.form')
                <input type="hidden" name="order" value="{{ $check['order'] }}">
                <label>{{ $ui->t('ui_issuer_service') }}
                    <select name="provider" required>
                        <option value=""></option>
                        @foreach($others as $s)
                            <option value="{{ $s['provider'] }}" @selected($refused && ($old['provider'] ?? '') === $s['provider'])>{{ $ui->label($s['label']) }}</option>
                        @endforeach
                        @if($check['owner'] !== 'nobody')<option value="nobody" @selected($refused && ($old['provider'] ?? '') === 'nobody')>{{ $ui->t('review_issuer_nobody') }}</option>@endif
                    </select>
                </label>
                <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500" value="{{ $refused ? $old['reason'] ?? '' : '' }}"></label>
                @if($check['duty'] !== '')<label class="af-check"><input type="checkbox" name="against_duty" value="1" required> {{ $ui->t('ui_issuer_reassign_duty_accept') }}</label>@endif
                <button type="submit" class="af-btn {{ $check['duty'] !== '' ? 'is-danger' : 'is-plain' }}">{{ $ui->t('ui_issuer_reassign_submit') }}</button>
            </form>
        </details>
    @endif
</section>
