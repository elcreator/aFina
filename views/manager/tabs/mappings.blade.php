@php
    $connections = $data['connections'] ?? [];
    $m = $data['mappings'] ?? null;
@endphp
@include('aFina::manager.partials.advice-notice')
@includeWhen(($data['examples'] ?? null) !== null, 'aFina::manager.partials.setting-help', ['guide' => $data['examples'] ?? null])
@if($connections === [])
    <p class="af-muted">{{ $ui->t('ui_connections_none') }}</p>
@else
    <form class="af-filters" method="get" action="{{ $ui->moduleUrl }}">
        <input type="hidden" name="tab" value="mappings">
        <label>{{ $ui->t('ui_connection') }}
            <select name="connection">
                @foreach($connections as $c)<option value="{{ $c['id'] }}" @selected(($data['connection'] ?? '') === $c['id'])>{{ $c['provider'] }} · {{ $c['environment'] }} · {{ $c['account'] }}</option>@endforeach
            </select>
        </label>
        <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_show') }}</button>
    </form>
    <p class="af-note">{{ $ui->t('ui_mappings_intro') }}</p>
@endif

@if(($data['mappings_failure'] ?? null) !== null)
    @php($problem = $ui->failure($data['mappings_failure']))
    <div class="af-alert af-error" role="alert"><strong>{{ $problem['title'] }}</strong> {{ $problem['detail'] }}</div>
@endif

@if($m !== null)
    @foreach($data['guides'] ?? [] as $guide)
        <p class="af-small"><code>{{ $guide['domain'] }}</code></p>
        @include('aFina::manager.partials.setting-help')
    @endforeach
    <h2>{{ $ui->t('ui_missing_title') }}</h2>
    @if($m['missing'] === [])
        <p class="af-muted">{{ $ui->t('ui_missing_none') }}</p>
    @else
        <div class="af-wrap"><table class="af-table">
            <thead><tr><th>{{ $ui->t('ui_domain') }}</th><th>{{ $ui->t('ui_key') }}</th><th>{{ $ui->t('ui_error_code') }}</th><th>{{ $ui->t('ui_failed_deliveries') }}</th><th></th></tr></thead>
            <tbody>
            @foreach($m['missing'] as $miss)
                <tr>
                    <td><code>{{ $miss['domain'] }}</code></td>
                    <td><code>{{ $miss['key'] }}</code></td>
                    <td>@if($miss['error_code'])<code>{{ $miss['error_code'] }}</code>@endif</td>
                    <td class="num">{{ $miss['deliveries'] }}@if($miss['mapped_now'])<div class="af-small af-muted">{{ $ui->t('ui_mapped_now') }}</div>@endif</td>
                    <td>
                        @if($canManage && !$miss['mapped_now'])
                            <form class="af-form" method="post" action="{{ $ui->action('mappings/save') }}">
                                @include('aFina::manager.partials.form')
                                <input type="hidden" name="connection" value="{{ $m['connection_id'] }}">
                                <input type="hidden" name="domain" value="{{ $miss['domain'] }}">
                                <input type="hidden" name="key" value="{{ $miss['key'] }}">
                                <label>{{ $ui->t('ui_value') }}<input type="text" name="value" required maxlength="4096"></label>
                                <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                                <button type="submit" class="af-btn">{{ $ui->t('ui_save_mapping') }}</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    @endif

    <h2>{{ $ui->t('ui_mappings_title') }}</h2>
    @if($m['mappings'] === [])
        <p class="af-muted">{{ $ui->t('ui_mappings_none') }}</p>
    @else
        <div class="af-wrap"><table class="af-table">
            <thead><tr><th>{{ $ui->t('ui_domain') }}</th><th>{{ $ui->t('ui_key') }}</th><th>{{ $ui->t('ui_value') }}</th><th>{{ $ui->t('ui_revision') }}</th><th>{{ $ui->t('ui_managed_by') }}</th><th></th></tr></thead>
            <tbody>
            @foreach($m['mappings'] as $row)
                <tr>
                    <td><code>{{ $row['domain'] }}</code>@if($row['source'] !== '')<div class="af-small af-muted">{{ $row['source'] }}</div>@endif</td>
                    <td><code>{{ $row['key'] }}</code></td>
                    <td><code>{{ is_scalar($row['value']) ? $row['value'] : $ui->json($row['value']) }}</code></td>
                    <td class="num">{{ $row['revision'] }}</td>
                    <td>{{ $row['managed_by'] }}<div class="af-small af-muted">{{ $row['origin'] }}</div></td>
                    <td>
                        @if($canManage && $row['managed_by'] === 'local')
                            <details class="af-act"><summary>{{ $ui->t('ui_change') }}</summary>
                                <form class="af-form" method="post" action="{{ $ui->action('mappings/save') }}">
                                    @include('aFina::manager.partials.form')
                                    <input type="hidden" name="connection" value="{{ $m['connection_id'] }}">
                                    <input type="hidden" name="domain" value="{{ $row['domain'] }}">
                                    <input type="hidden" name="key" value="{{ $row['key'] }}">
                                    <input type="hidden" name="source" value="{{ $row['source'] }}">
                                    <input type="hidden" name="expected_revision" value="{{ $row['revision'] }}">
                                    {{-- Not prefilled: the list shows values masked where they look like secrets. --}}
                                    <label>{{ $ui->t('ui_new_value') }}<input type="text" name="value" required maxlength="4096"></label>
                                    <label class="af-check"><input type="checkbox" name="json" value="1" @checked(!is_scalar($row['value']))> {{ $ui->t('ui_value_json') }}</label>
                                    <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                                    <button type="submit" class="af-btn">{{ $ui->t('ui_save_mapping') }}</button>
                                </form>
                            </details>
                            <details class="af-act"><summary>{{ $ui->t('ui_delete') }}</summary>
                                <form class="af-form" method="post" action="{{ $ui->action('mappings/delete') }}">
                                    @include('aFina::manager.partials.form')
                                    <input type="hidden" name="connection" value="{{ $m['connection_id'] }}">
                                    <input type="hidden" name="domain" value="{{ $row['domain'] }}">
                                    <input type="hidden" name="key" value="{{ $row['key'] }}">
                                    <input type="hidden" name="source" value="{{ $row['source'] }}">
                                    <input type="hidden" name="expected_revision" value="{{ $row['revision'] }}">
                                    <p class="af-small">{{ $ui->t('ui_delete_warning') }}</p>
                                    <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                                    <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_confirm_delete') }}</label>
                                    <button type="submit" class="af-btn is-danger">{{ $ui->t('ui_delete') }}</button>
                                </form>
                            </details>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    @endif

    @if($canManage)
        <h3>{{ $ui->t('ui_mapping_new') }}</h3>
        <form class="af-form" method="post" action="{{ $ui->action('mappings/save') }}">
            @include('aFina::manager.partials.form')
            <input type="hidden" name="connection" value="{{ $m['connection_id'] }}">
            <label>{{ $ui->t('ui_domain') }}<input type="text" name="domain" required maxlength="64" placeholder="product_sku"></label>
            <label>{{ $ui->t('ui_key') }}<input type="text" name="key" required maxlength="191"></label>
            <label>{{ $ui->t('ui_value') }}<input type="text" name="value" required maxlength="4096"></label>
            <label class="af-check"><input type="checkbox" name="json" value="1"> {{ $ui->t('ui_value_json') }}</label>
            <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
            <button type="submit" class="af-btn">{{ $ui->t('ui_save_mapping') }}</button>
        </form>
    @endif
@endif
