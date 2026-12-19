@php
    $label = [];
    foreach ($data['services'] ?? [] as $s) {
        $label[$s['provider']] = $ui->label($s['label']);
    }
    $name = fn (?string $provider) => match ($provider) { null, '' => $ui->t('ui_issuer_undecided'), 'nobody' => $ui->t('ui_issuer_nobody'), default => $label[$provider] ?? $provider };
    $environment = $data['environment'] ?? 'live';
    $rules = $data['rules'] ?? [];
    $editable = $canManage && ($data['installed'] ?? false) && $data['editable'];
    // After somebody else's change the numbers may mean other rules: the refused form is not filled in again.
    $stale = $failure?->error === 'afina.conflict';
    $again = $stale || ($old['environment'] ?? '') !== $environment ? '' : ($old['action'] ?? '');
    $edit = $stale ? null : ($rules[(int) ($filters['edit'] ?? 0) - 1] ?? null);
    $connected = count(array_filter($data['services'] ?? [], fn ($s) => $s['connected'] === true));
@endphp
@if(isset($data['environment']))
<nav class="af-filters" aria-label="{{ $ui->t('ui_environment') }}">
    @foreach($data['environments'] as $e)
        <a class="af-btn {{ $e['environment'] === $environment ? '' : 'is-plain' }}" href="{{ $ui->url(['tab' => 'issuers', 'environment' => $e['environment']]) }}" @if($e['environment'] === $environment) aria-current="page" @endif>{{ $ui->t('ui_issuer_env_' . $e['environment']) }} ({{ $ui->t('ui_issuer_env_rules', ['n' => $e['rules']]) }})</a>
    @endforeach
</nav>

@if($data['problem'] !== null)
    @include('aFina::manager.partials.issuer-problems', ['problems' => [$environment => $data['problem']], 'link' => false])
@endif
@foreach($data['errors'] as $error)
    <p class="af-alert af-error">{{ $error }}</p>
@endforeach
@if($data['waiting'] > 0)
    <p>{{ $ui->t('ui_issuer_waiting', ['n' => $data['waiting']]) }} <a href="{{ $ui->url(['tab' => 'reviews', 'source' => 'document_issuer']) }}">{{ $ui->t('ui_issuer_waiting_link') }}</a></p>
@endif
<p class="af-note">{{ $ui->t('ui_issuer_rules_hint') }}</p>

<h2>{{ $ui->t('ui_issuer_services') }}</h2>
@if($data['services'] === [])
    <p class="af-muted">{{ $ui->t('ui_issuer_services_none') }}</p>
@else
    <div class="af-wrap"><table class="af-table">
        <thead><tr><th>{{ $ui->t('ui_issuer_service') }}</th><th>{{ $ui->t('ui_issuer_state') }}</th></tr></thead>
        <tbody>
        @foreach($data['services'] as $s)
            <tr>
                <td>{{ $label[$s['provider']] }} <code>{{ $s['provider'] }}</code></td>
                <td><span class="af-badge {{ $s['connected'] === true ? 'is-ok' : ($s['connected'] === null ? 'is-warn' : '') }}">{{ $ui->t($s['connected'] === true ? 'ui_issuer_connected' : ($s['connected'] === null ? 'ui_issuer_unknown' : 'ui_issuer_not_connected')) }}</span></td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
    @if($connected === 1 && $rules === [] && !in_array(null, array_column($data['services'], 'connected'), true))
        <p class="af-note">{{ $ui->t('ui_issuer_single') }}</p>
    @endif
@endif

<h2>{{ $ui->t('ui_issuer_rules') }}</h2>
<p class="af-note">{{ $ui->t('ui_issuer_order_note') }} {{ $ui->t('ui_issuer_rules_countries') }}</p>
@if($data['source'] === 'database' || $data['configured'] > 0)
    <p class="af-note">{{ $ui->t('ui_issuer_source_' . $data['source']) }}
        @if($data['updated_by']){{ $ui->t('ui_issuer_updated', ['time' => $ui->time($data['updated_at']), 'actor' => $data['updated_by']]) }}@endif
    </p>
@endif
@if($rules === [])
    <p class="af-muted">{{ $ui->t('ui_issuer_rules_none') }}</p>
@else
    <div class="af-wrap"><table class="af-table">
        <thead><tr><th>#</th><th>{{ $ui->t('ui_issuer_conditions') }}</th><th>{{ $ui->t('ui_issuer_service') }}</th>@if($editable)<th></th>@endif</tr></thead>
        <tbody>
        @foreach($rules as $rule)
            @php($mine = ($old['rule'] ?? '') === (string) $rule['number'])
            <tr>
                <td class="num">{{ $rule['number'] }}</td>
                <td>
                    @include('aFina::manager.partials.issuer-match', ['rule' => $rule])
                    @if($rule['error'] !== null)<p class="af-alert af-error af-small">{{ ucfirst($rule['error']) }}.</p>@endif
                    @if($rule['unreached'] !== null)<p class="af-alert af-warn af-small">{{ $ui->t('ui_issuer_rule_' . $rule['unreached']) }}</p>@endif
                </td>
                <td>
                    @if($rule['provider'] !== null){{ $name($rule['provider']) }}@endif
                    @if($rule['connected'] === false)<p class="af-alert af-warn af-small">{{ $ui->t('ui_issuer_rule_not_connected') }}</p>@endif
                </td>
                @if($editable)
                    <td>
                        <a href="{{ $ui->url(['edit' => $rule['number']]) }}#issuer-edit">{{ $ui->t('ui_change') }}</a>
                        @if(count($rules) > 1)
                            <details class="af-act" @if($again === 'move' && $mine) open @endif><summary>{{ $ui->t('ui_issuer_move') }}</summary>
                                <form class="af-form" method="post" action="{{ $ui->action('issuers/rules') }}">
                                    <input type="hidden" name="rule" value="{{ $rule['number'] }}">
                                    <label>{{ $ui->t('ui_issuer_place') }}
                                        <select name="position" required>
                                            @foreach($rules as $other)
                                                @continue($other['number'] === $rule['number'])
                                                <option value="{{ $other['number'] }}" @selected($again === 'move' && $mine && ($old['position'] ?? '') === (string) $other['number'])>{{ $ui->t('ui_issuer_place_number', ['n' => $other['number']]) }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    @include('aFina::manager.partials.issuer-change', ['action' => 'move', 'refused' => $again === 'move' && $mine, 'confirm' => null, 'button' => 'ui_issuer_move', 'tone' => 'is-plain'])
                                </form>
                            </details>
                        @endif
                        <details class="af-act" @if($again === 'delete' && $mine) open @endif><summary>{{ $ui->t('ui_delete') }}</summary>
                            <form class="af-form" method="post" action="{{ $ui->action('issuers/rules') }}">
                                <input type="hidden" name="rule" value="{{ $rule['number'] }}">
                                @include('aFina::manager.partials.issuer-change', ['action' => 'delete', 'refused' => $again === 'delete' && $mine, 'confirm' => 'ui_issuer_confirm_delete', 'button' => 'ui_delete', 'tone' => 'is-danger'])
                            </form>
                        </details>
                    </td>
                @endif
            </tr>
        @endforeach
        </tbody>
    </table></div>
@endif
@if(!$data['gaps_checked'])
    <p class="af-alert af-warn" style="margin-top:.75rem">{{ $ui->t('ui_issuer_gaps_unchecked') }}</p>
@elseif($data['gaps'] !== [])
    <div class="af-alert af-warn" style="margin-top:.75rem">
        @include('aFina::manager.partials.issuer-gaps', ['gaps' => $data['gaps']])
    </div>
@endif

@if($editable && $edit !== null)
    @php($refused = $again === 'change' && ($old['rule'] ?? '') === (string) $edit['number'])
    <section class="af-panel" id="issuer-edit">
        <h3>{{ $ui->t('ui_issuer_change', ['n' => $edit['number']]) }}</h3>
        <form method="post" action="{{ $ui->action('issuers/rules') }}">
            <input type="hidden" name="rule" value="{{ $edit['number'] }}">
            @include('aFina::manager.partials.issuer-rule-fields', ['value' => $refused ? $old : ['provider' => $edit['provider'] ?? '']
                + array_map(fn ($values) => implode(', ', $values), array_replace($edit['match'], count($edit['match']['buyer'] ?? []) > 1 ? ['buyer' => ['*']] : []))])
            <div class="af-form">
                @include('aFina::manager.partials.issuer-change', ['action' => 'change', 'refused' => $refused, 'confirm' => null, 'button' => 'ui_issuer_save', 'tone' => ''])
                <a href="{{ $ui->url(['edit' => null]) }}">{{ $ui->t('ui_issuer_close') }}</a>
            </div>
        </form>
    </section>
@elseif($editable && $data['services'] !== [])
    @php($refused = $again === 'add')
    <section class="af-panel">
        <h3>{{ $ui->t('ui_issuer_add') }}</h3>
        <form method="post" action="{{ $ui->action('issuers/rules') }}">
            @include('aFina::manager.partials.issuer-rule-fields', ['value' => $refused ? $old : []])
            <div class="af-form">
                @if($rules !== [])
                    <label>{{ $ui->t('ui_issuer_place') }}
                        <select name="position">
                            <option value="">{{ $ui->t('ui_issuer_place_last') }}</option>
                            @foreach($rules as $rule)
                                <option value="{{ $rule['number'] }}" @selected($refused && ($old['position'] ?? '') === (string) $rule['number'])>{{ $ui->t('ui_issuer_place_before', ['n' => $rule['number']]) }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
                @include('aFina::manager.partials.issuer-change', ['action' => 'add', 'refused' => $refused, 'confirm' => null, 'button' => 'ui_issuer_add', 'tone' => ''])
            </div>
        </form>
    </section>
@endif
@if($canManage && $data['installed'] && !$data['editable'])
    @if($data['configured'] === 0)
        <p class="af-note">{{ $ui->t('ui_issuer_copy_unreadable') }}</p>
    @endif
    <form class="af-form" method="post" action="{{ $ui->action('issuers/rules') }}">
        @include('aFina::manager.partials.issuer-change', ['action' => 'copy', 'refused' => $again === 'copy', 'confirm' => 'ui_issuer_copy_confirm', 'button' => 'ui_issuer_copy', 'tone' => ''])
    </form>
@elseif($editable && $data['source'] === 'database' && $data['configured_valid'])
    <details class="af-act" @if($again === 'reset') open @endif><summary>{{ $ui->t('ui_issuer_reset') }}</summary>
        <p class="af-small">{{ $ui->t('ui_issuer_reset_note', ['n' => $data['configured']]) }}</p>
        <form class="af-form" method="post" action="{{ $ui->action('issuers/rules') }}">
            @include('aFina::manager.partials.issuer-change', ['action' => 'reset', 'refused' => $again === 'reset', 'confirm' => 'ui_issuer_reset_confirm', 'button' => 'ui_issuer_reset', 'tone' => 'is-danger'])
        </form>
    </details>
@endif

@if($data['can_check'])
    <h2 id="issuer-check">{{ $ui->t('ui_issuer_check') }}</h2>
    <p class="af-note">{{ $ui->t('ui_issuer_check_note') }}</p>
    <form class="af-filters" method="get" action="{{ $ui->moduleUrl }}#issuer-check">
        <input type="hidden" name="tab" value="issuers">
        <input type="hidden" name="environment" value="{{ $environment }}">
        <label>{{ $ui->t('ui_issuer_check_order') }}<input type="text" name="order" required maxlength="191" value="{{ $filters['order'] ?? '' }}"></label>
        <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_issuer_check_submit') }}</button>
    </form>
    @if($data['check_failure'] !== null)
        @php($problem = $ui->failure($data['check_failure']))
        <div class="af-alert af-error" role="alert"><strong>{{ $problem['title'] }}</strong> {{ $problem['detail'] }}</div>
    @endif
    @if($data['check'] !== null)
        @include('aFina::manager.partials.issuer-check', ['check' => $data['check'], 'name' => $name])
    @endif
@endif

<h2>{{ $ui->t('ui_issuer_history') }}</h2>
@if($data['changes'] === [])
    <p class="af-muted">{{ $ui->t('ui_issuer_history_none') }}</p>
@else
    <div class="af-wrap"><table class="af-table">
        <thead><tr><th>{{ $ui->t('ui_issuer_when') }}</th><th>{{ $ui->t('ui_issuer_who') }}</th><th>{{ $ui->t('ui_issuer_what') }}</th><th>{{ $ui->t('ui_reason') }}</th><th>{{ $ui->t('ui_issuer_before') }}</th></tr></thead>
        <tbody>
        @foreach($data['changes'] as $change)
            <tr>
                <td>{{ $ui->time($change['at']) }}</td>
                <td>{{ $change['actor'] }}</td>
                <td>{{ $ui->t('ui_issuer_action_' . $change['action']) }}</td>
                <td>{{ $change['reason'] }}</td>
                <td>
                    @if($change['before'] === null)
                        {{ $ui->t('ui_issuer_from_config') }}
                    @elseif($change['before'] === [])
                        {{ $ui->t('ui_issuer_rules_none') }}
                    @else
                        <details class="af-act"><summary>{{ $ui->t('ui_issuer_env_rules', ['n' => count($change['before'])]) }}</summary>
                            <ol>
                                @foreach($change['before'] as $rule)
                                    <li>
                                        @include('aFina::manager.partials.issuer-match', ['rule' => $rule])
                                        @if($rule['provider'] !== null)<strong>{{ $name($rule['provider']) }}</strong>@endif
                                    </li>
                                @endforeach
                            </ol>
                        </details>
                    @endif
                </td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
@endif
@endif
