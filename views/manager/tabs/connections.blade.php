@php
    $statusBadge = ['active' => 'is-ok', 'degraded' => 'is-warn', 'paused' => 'is-warn', 'pending_auth' => 'is-warn', 'needs_reauth' => 'is-bad', 'error' => 'is-bad', 'disabled' => ''];
@endphp
@if(($data['connections'] ?? []) === [])
    <p class="af-muted">{{ $ui->t('ui_connections_none') }}</p>
@else
    <div class="af-wrap"><table class="af-table">
        <thead><tr>
            <th>{{ $ui->t('ui_provider') }}</th><th>{{ $ui->t('ui_type') }}</th><th>{{ $ui->t('ui_environment') }}</th><th>{{ $ui->t('ui_account') }}</th>
            <th>{{ $ui->t('ui_status') }}</th><th>{{ $ui->t('ui_sync_mode') }}</th><th>{{ $ui->t('ui_managed_by') }}</th><th>{{ $ui->t('ui_credentials') }}</th><th></th>
        </tr></thead>
        <tbody>
        @foreach($data['connections'] as $c)
            <tr>
                <td>{{ $c['provider'] }}<div class="af-small af-muted"><code>{{ $c['id'] }}</code></div></td>
                <td>{{ $c['type'] }}</td>
                <td><span class="af-badge {{ $c['environment'] === 'live' ? 'is-ok' : '' }}">{{ $c['environment'] }}</span></td>
                <td>{{ $c['account'] }}</td>
                <td><span class="af-badge {{ $statusBadge[$c['status']] ?? '' }}">{{ $c['status'] }}</span>
                    @if(($c['status_reason'] ?? null) !== null)<div class="af-small">{{ $ui->t('ui_status_reason', ['reason' => $c['status_reason']]) }}</div>@endif
                    @if(($c['status_changed_at'] ?? null) !== null)<div class="af-small af-muted">{{ $ui->t('ui_status_changed_at', ['time' => $ui->time($c['status_changed_at'])]) }}</div>@endif
                    @if(($c['throttled_until'] ?? null) !== null)<div class="af-small"><span class="af-badge is-warn">{{ $ui->t('ui_throttled_until', ['time' => $ui->time($c['throttled_until'])]) }}</span></div>@endif
                </td>
                <td>{{ $c['sync_mode'] }}@if($c['polling_owner'] !== '')<div class="af-small af-muted">{{ $ui->t('ui_polling_owner', ['owner' => $c['polling_owner']]) }}</div>@endif</td>
                <td>{{ $c['managed_by'] }}</td>
                <td>{{ $ui->t($c['has_credentials'] ? 'ui_credentials_present' : 'ui_credentials_missing') }}</td>
                <td><a href="{{ $ui->url(['tab' => 'mappings', 'connection' => $c['id']]) }}">{{ $ui->t('tab_mappings') }}</a></td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
    <p class="af-note">{{ $ui->t('ui_connections_secrets') }}</p>
@endif

@if(($data['payment_methods'] ?? null) !== null)
    @php
        $methods = $data['payment_methods']['payment_methods'];
        $offers = $data['payment_methods']['offers'];
    @endphp
    <h2>{{ $ui->t('ui_payment_methods_title') }}</h2>
    <p class="af-note">{{ $ui->t('ui_payment_methods_intro') }}</p>
    @if($methods !== [])
        <div class="af-wrap"><table class="af-table">
            <thead><tr><th>{{ $ui->t('ui_method') }}</th><th>{{ $ui->t('ui_provider') }}</th><th>{{ $ui->t('ui_position') }}</th><th>{{ $ui->t('ui_active') }}</th><th>{{ $ui->t('ui_checkout') }}</th></tr></thead>
            <tbody>
            @foreach($methods as $m)
                <tr>
                    <td>{{ $m['method'] }}</td>
                    <td>{{ $m['provider'] }}</td>
                    <td class="num">{{ $m['position'] }}</td>
                    <td>{{ $ui->t($m['active'] ? 'ui_yes' : 'ui_no') }}</td>
                    <td>
                        @if($m['available'])
                            <span class="af-badge is-ok">{{ $ui->t('ui_available') }}</span>
                        @else
                            <span class="af-badge is-warn">{{ $ui->has('availability_' . $m['reason']) ? $ui->t('availability_' . $m['reason']) : $m['reason'] }}</span>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    @endif
    @if($canManage)
        @forelse($offers as $offer)
            @php($open = $offer['methods'] === [] ? null : array_values(array_diff($offer['methods'], $offer['added'])))
            @if($open !== [])
                <form class="af-form" method="post" action="{{ $ui->action('payment-methods/add') }}">
                    @include('aFina::manager.partials.form')
                    <input type="hidden" name="connection" value="{{ $offer['connection_id'] }}">
                    <strong>{{ $offer['provider'] }}</strong>
                    <label>{{ $ui->t('ui_method') }}
                        @if($open === null)
                            <input type="text" name="method" required pattern="[a-z][a-z0-9_]{0,31}">
                        @else
                            <select name="method" required>@foreach($open as $code)<option value="{{ $code }}">{{ $code }}</option>@endforeach</select>
                        @endif
                    </label>
                    <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                    <button type="submit" class="af-btn">{{ $ui->t('ui_add_payment_method') }}</button>
                </form>
            @endif
        @empty
            <p class="af-muted">{{ $ui->t('ui_payment_offers_none') }}</p>
        @endforelse
    @endif
@endif
