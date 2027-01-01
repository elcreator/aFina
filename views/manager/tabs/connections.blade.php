@php
    $statusBadge = ['active' => 'is-ok', 'degraded' => 'is-warn', 'paused' => 'is-warn', 'pending_auth' => 'is-warn', 'needs_reauth' => 'is-bad', 'error' => 'is-bad', 'disabled' => ''];
    $edit = $data['edit'] ?? null;
    $add = $data['add'] ?? null;
    $ec = $edit['connection'] ?? null;
    $editSettings = $edit === null ? [] : array_values(array_filter($edit['fields'], static fn ($f) => !$f['secret']));
    $editSecrets = $edit === null ? [] : array_values(array_filter($edit['fields'], static fn ($f) => $f['secret']));
    $addSecrets = $add === null ? [] : array_values(array_filter($add['fields'], static fn ($f) => $f['secret']));
@endphp
@include('aFina::manager.partials.advice-notice')
@includeWhen(($data['examples'] ?? null) !== null, 'aFina::manager.partials.setting-help', ['guide' => $data['examples'] ?? null])
@if(($oauth['outcome'] ?? null) !== null)
    <div class="af-alert {{ $oauth['outcome'] === 'connected' ? 'af-ok' : 'af-error' }}" role="status">{{ $ui->t('oauth_outcome_' . $oauth['outcome']) }}</div>
@endif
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
                    @if(($c['last_check']['message'] ?? '') !== '')<div class="af-small af-muted">{{ $c['last_check']['message'] }}</div>@endif
                    @include('aFina::manager.partials.connection-tests', ['tests' => $c['tests'] ?? null])
                    @if(($c['status_reason'] ?? null) !== null)<div class="af-small">{{ $ui->t('ui_status_reason', ['reason' => $c['status_reason']]) }}</div>@endif
                    @if(($c['status_changed_at'] ?? null) !== null)<div class="af-small af-muted">{{ $ui->t('ui_status_changed_at', ['time' => $ui->time($c['status_changed_at'])]) }}</div>@endif
                    @if(($c['throttled_until'] ?? null) !== null)<div class="af-small"><span class="af-badge is-warn">{{ $ui->t('ui_throttled_until', ['time' => $ui->time($c['throttled_until'])]) }}</span></div>@endif
                </td>
                <td>{{ $c['sync_mode'] }}@if($c['polling_owner'] !== '')<div class="af-small af-muted">{{ $ui->t('ui_polling_owner', ['owner' => $c['polling_owner']]) }}</div>@endif</td>
                <td>{{ $c['managed_by'] }}</td>
                <td>{{ $ui->t($c['has_credentials'] ? 'ui_credentials_present' : 'ui_credentials_missing') }}</td>
                <td><a href="{{ $ui->url(['tab' => 'mappings', 'connection' => $c['id']]) }}">{{ $ui->t('tab_mappings') }}</a>
                    @if($canManage)<div><a href="{{ $ui->url(['tab' => 'connections', 'edit' => $c['id']]) }}">{{ $ui->t('ui_connection_edit') }}</a></div>@endif
                    @if(($c['links'] ?? []) !== [])<div>@include('aFina::manager.partials.links', ['links' => $c['links']])</div>@endif</td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
    <p class="af-note">{{ $ui->t('ui_connections_secrets') }}</p>
@endif

@if($canManage)
    @if(($data['edit_failure'] ?? null) !== null)
        <p class="af-alert af-error">{{ $ui->failure($data['edit_failure'])['detail'] }}</p>
    @endif

    @if($edit !== null)
        <section class="af-panel">
            <h2>{{ $ui->t('ui_connection_edit_title', ['provider' => $edit['provider']['name'] ?? $ec['provider'], 'environment' => $ec['environment']]) }}</h2>
            <p><span class="af-badge {{ $statusBadge[$ec['status']] ?? '' }}">{{ $ec['status'] }}</span>
                @if($ec['last_check'] !== null)
                    <span class="af-small af-muted">{{ $ui->t('ui_connection_last_check') }}: {{ $ui->time($ec['last_check']['checked_at']) }}</span>
                    @if($ec['last_check']['message'] !== '')<div class="af-small">{{ $ec['last_check']['message'] }}</div>
                    @elseif(!$ec['last_check']['checked'])<div class="af-small af-muted">{{ $ui->t('ui_connection_not_checked') }}</div>@endif
                @endif
            </p>
            @include('aFina::manager.partials.connection-tests', ['tests' => $ec['tests'] ?? null])
            @if(($ec['last_check']['checks'] ?? []) !== [])
                <h3>{{ $ui->t('ui_connection_check_details') }}</h3>
                <dl class="af-small">
                    @foreach($ec['last_check']['checks'] as $checkKey => $checkValue)
                        <dt class="af-muted">{{ $checkKey }}</dt>
                        <dd><code style="user-select:all;word-break:break-all">{{ is_bool($checkValue) ? ($checkValue ? 'true' : 'false') : (string) $checkValue }}</code></dd>
                    @endforeach
                </dl>
            @endif
            @if(($edit['webhook'] ?? null) !== null)
                <h3>{{ $ui->t('ui_connection_webhook') }}</h3>
                @if($edit['webhook']['url'] === null)
                    <p class="af-note">{{ $ui->t('ui_connection_webhook_no_site', ['setting' => $edit['webhook']['missing_setting']]) }}</p>
                @else
                    <div class="af-form">
                        <label>{{ $ui->t('ui_connection_webhook_address') }}<input type="text" id="af-webhook-address" readonly size="80" value="{{ $edit['webhook']['url'] }}"></label>
                        <button type="button" class="af-btn is-plain" onclick="const f = document.getElementById('af-webhook-address'); f.select(); navigator.clipboard ? navigator.clipboard.writeText(f.value) : document.execCommand('copy')">{{ $ui->t('ui_oauth_copy') }}</button>
                    </div>
                    <p class="af-note">{{ $ui->t('ui_connection_webhook_note', ['setting' => \Elcreator\aFina\Webhooks\WebhookEndpoints::SITE_URL_SETTING]) }}</p>
                @endif
                @if($edit['webhook']['events'] !== [])
                    <p>{{ $ui->t('ui_connection_webhook_events') }}</p>
                    <ul class="af-small">
                        @foreach($edit['webhook']['events'] as $event)
                            <li><code style="user-select:all">{{ $event }}</code></li>
                        @endforeach
                    </ul>
                @endif
            @endif
            @if($ec['managed_by'] === 'config')
                <p class="af-note">{{ $ui->t('ui_connection_managed_config', ['key' => (string) $ec['config_key']]) }}</p>
            @else
                {{-- The settings are previewed before they are saved; secrets are no settings and have a form of their own. --}}
                <form method="post" action="{{ $ui->action('settings/preview') }}">
                    @include('aFina::manager.partials.form')
                    <input type="hidden" name="form" value="connection">
                    <input type="hidden" name="action" value="update">
                    <input type="hidden" name="connection" value="{{ $ec['id'] }}">
                    <input type="hidden" name="expected_revision" value="{{ $ec['config_revision'] }}">
                    @if($editSettings !== [])
                        <h3>{{ $ui->t('ui_settings') }}</h3>
                    @endif
                    <div class="af-fields">
                        @foreach($edit['fields'] as $field)
                            {{-- Shown only where an earlier version stored a mode unlike the environment. --}}
                            @continue(($edit['provider']['repeats_environment'] ?? false) && $field['key'] === 'environment' && ($field['value'] ?? null) === $ec['environment'])
                            @unless($field['secret'])
                                @include('aFina::manager.partials.connection-field', ['field' => $field])
                            @endunless
                        @endforeach
                    </div>
                    <div class="af-form">
                        @include('aFina::manager.partials.setting-date')
                        <button type="submit" class="af-btn">{{ $ui->t('ui_set_review_button') }}</button>
                    </div>
                </form>
                @if($editSecrets !== [])
                    <form method="post" action="{{ $ui->action('connections/save') }}">
                        @include('aFina::manager.partials.form')
                        <input type="hidden" name="action" value="credentials">
                        <input type="hidden" name="connection" value="{{ $ec['id'] }}">
                        <input type="hidden" name="credentials_revision" value="{{ $ec['credentials_revision'] }}">
                        <h3>{{ $ui->t('ui_secrets') }}</h3>
                        <p class="af-note">{{ $ui->t('ui_connection_secrets_note') }}</p>
                        <div class="af-fields">
                            @foreach($edit['fields'] as $field)
                                @if($field['secret'])
                                    @include('aFina::manager.partials.connection-field', ['field' => $field])
                                @endif
                            @endforeach
                        </div>
                        <div class="af-form">
                            <label>{{ $ui->t('ui_reason') }} ({{ $ui->t('ui_optional') }})<input type="text" name="reason" maxlength="500"></label>
                            <button type="submit" class="af-btn">{{ $ui->t('ui_connection_save') }}</button>
                        </div>
                    </form>
                @endif
            @endif
            @if(($edit['oauth'] ?? null) !== null)
                <h3>{{ $ui->t('ui_oauth_title') }}</h3>
                <p>{{ $ui->t($edit['oauth']['connected'] ? 'ui_oauth_connected' : 'ui_oauth_not_connected') }}</p>
                @if($ec['status'] !== 'disabled')
                    {{-- A window of its own: the module is shown in the manager's frame, and providers refuse to be framed.
                         With window.open() blocked, the form opens the same target as a tab. --}}
                    <form class="af-form" id="af-oauth-connect" method="post" target="afina-oauth" action="{{ $ui->action('connections/oauth/connect') }}"
                        data-connection="{{ $ec['id'] }}" data-card="{{ $ui->url(['tab' => 'connections', 'edit' => $ec['id']]) }}">
                        @include('aFina::manager.partials.form')
                        <input type="hidden" name="connection" value="{{ $ec['id'] }}">
                        <button type="submit" class="af-btn">{{ $ui->t($edit['oauth']['connected'] ? 'ui_oauth_reconnect' : 'ui_oauth_connect') }}</button>
                    </form>
                    <p class="af-note">{{ $ui->t('ui_oauth_window') }}</p>
                    <script>
                        (function () {
                            var started = false, form = document.getElementById('af-oauth-connect');
                            form.addEventListener('submit', function () {
                                started = true;
                                var opened = window.open('', this.target, 'popup,width=760,height=820');
                                if (opened) opened.focus();
                            });
                            if (!window.BroadcastChannel) return;
                            // Only the page that started the connect answers: another tab may hold an unsaved form.
                            var channel = new BroadcastChannel('afina-oauth');
                            channel.onmessage = function (e) {
                                var done = e.data || {};
                                if (!started || done.connection !== form.dataset.connection || !/^[a-z_]+$/.test(done.outcome || '')) return;
                                channel.postMessage({seen: done.connection});
                                setTimeout(function () { location.replace(form.dataset.card + '&oauth=' + done.outcome); }, 100);
                            };
                        })();
                    </script>
                @endif
                @if(($oauth['callback'] ?? '') !== '')
                    <div class="af-form">
                        <label>{{ $ui->t('ui_oauth_redirect_uri') }}<input type="text" id="af-oauth-callback" readonly size="60" value="{{ $oauth['callback'] }}"></label>
                        <button type="button" class="af-btn is-plain" onclick="const f = document.getElementById('af-oauth-callback'); f.select(); navigator.clipboard ? navigator.clipboard.writeText(f.value) : document.execCommand('copy')">{{ $ui->t('ui_oauth_copy') }}</button>
                    </div>
                    <p class="af-note">{{ $ui->t('ui_oauth_redirect_note') }}</p>
                    @if($edit['oauth']['redirect_moved'] ?? false)
                        <p class="af-note">{{ $ui->t('ui_oauth_redirect_moved') }}</p>
                    @endif
                    @if($oauth['local'])
                        <p class="af-note">{{ $ui->t('ui_oauth_localhost') }}</p>
                    @endif
                @else
                    <p class="af-note">{{ $ui->t('ui_oauth_no_callback') }}</p>
                @endif
            @endif
            <div class="af-form">
                <form method="post" action="{{ $ui->action('connections/test') }}">
                    @include('aFina::manager.partials.form')
                    <input type="hidden" name="connection" value="{{ $ec['id'] }}">
                    <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_connection_test') }}</button>
                </form>
                @if($ec['managed_by'] !== 'config')
                    <form method="post" action="{{ $ui->action('connections/save') }}">
                        @include('aFina::manager.partials.form')
                        <input type="hidden" name="action" value="{{ $ec['status'] === 'disabled' || $ec['status'] === 'paused' ? 'enable' : 'disable' }}">
                        <input type="hidden" name="connection" value="{{ $ec['id'] }}">
                        <input type="hidden" name="expected_revision" value="{{ $ec['config_revision'] }}">
                        <button type="submit" class="af-btn is-plain">{{ $ui->t($ec['status'] === 'disabled' || $ec['status'] === 'paused' ? 'ui_connection_enable' : 'ui_connection_disable') }}</button>
                    </form>
                @endif
            </div>
            @if($ec['managed_by'] !== 'config')
                <details class="af-act">
                    <summary>{{ $ui->t('ui_connection_delete') }}</summary>
                    <form class="af-form" method="post" action="{{ $ui->action('connections/save') }}">
                        @include('aFina::manager.partials.form')
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="connection" value="{{ $ec['id'] }}">
                        <input type="hidden" name="expected_revision" value="{{ $ec['config_revision'] }}">
                        <label>{{ $ui->t('ui_reason') }} ({{ $ui->t('ui_optional') }})<input type="text" name="reason" maxlength="500"></label>
                        <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_connection_confirm_delete') }}</label>
                        <button type="submit" class="af-btn is-danger">{{ $ui->t('ui_connection_delete') }}</button>
                    </form>
                </details>
            @endif
            <p><a href="{{ $ui->url(['tab' => 'connections']) }}">{{ $ui->t('ui_connection_close') }}</a></p>
        </section>
    @elseif($add !== null)
        <section class="af-panel">
            <h2>{{ $ui->t('ui_connection_add_title', ['provider' => $add['name']]) }}</h2>
            <form method="post" action="{{ $ui->action('connections/save') }}">
                @include('aFina::manager.partials.form')
                <input type="hidden" name="action" value="create">
                <input type="hidden" name="provider" value="{{ $add['provider'] }}">
                <div class="af-fields">
                    <label>{{ $ui->t('ui_environment') }}
                        <select name="environment">@foreach($add['environments'] as $environment)<option value="{{ $environment }}">{{ $environment }}</option>@endforeach</select>
                    </label>
                    @php
                        // The browser checks the provider's account form before posting; the server checks it again.
                        $accountPattern = $add['account_pattern'] ?? '';
                        $accountHelp = $add['account_help'] ?? '';
                    @endphp
                    {{-- A provider whose own setting names the account is not asked twice. --}}
                    @if(($add['account_field'] ?? '') === '')
                    <label>
                        <span>{{ $ui->t('ui_account') }} <span class="af-small">({{ $ui->t($accountPattern !== '' && !($add['deferred_account'] ?? false) ? 'ui_required' : 'ui_optional') }})</span></span>
                        <input type="text" name="account" maxlength="191"
                            @if($accountPattern !== '') pattern="{{ $accountPattern }}" @unless($add['deferred_account'] ?? false) required @endunless @endif
                            @if($accountHelp !== '') title="{{ $accountHelp }}" @endif>
                        @if($accountHelp !== '')<span class="af-small">{{ $accountHelp }}</span>@endif
                    </label>
                    @endif
                    @foreach($add['fields'] as $field)
                        {{-- The Environment above is this setting too. --}}
                        @continue(($add['repeats_environment'] ?? false) && $field['key'] === 'environment')
                        @unless($field['secret'])
                            @include('aFina::manager.partials.connection-field', ['field' => $field, 'creating' => true])
                        @endunless
                    @endforeach
                </div>
                @if($addSecrets !== [])
                    <h3>{{ $ui->t('ui_secrets') }}</h3>
                    <p class="af-note">{{ $ui->t('ui_connection_secrets_note') }}</p>
                    <div class="af-fields">
                        @foreach($add['fields'] as $field)
                            @if($field['secret'])
                                @include('aFina::manager.partials.connection-field', ['field' => $field, 'creating' => true])
                            @endif
                        @endforeach
                    </div>
                @endif
                @if(($add['oauth'] ?? false) && ($oauth['callback'] ?? '') !== '')
                    <label>{{ $ui->t('ui_oauth_redirect_uri') }}<input type="text" class="af-wide" readonly value="{{ $oauth['callback'] }}">
                        <span class="af-small">{{ $ui->t('ui_oauth_redirect_note') }}</span></label>
                @endif
                <div class="af-form">
                    <label>{{ $ui->t('ui_reason') }} ({{ $ui->t('ui_optional') }})<input type="text" name="reason" maxlength="500"></label>
                    <button type="submit" class="af-btn">{{ $ui->t('ui_connection_create') }}</button>
                    <a href="{{ $ui->url(['tab' => 'connections']) }}">{{ $ui->t('ui_connection_close') }}</a>
                </div>
            </form>
        </section>
    @else
        <h2>{{ $ui->t('ui_connection_add') }}</h2>
        @if(($data['providers'] ?? []) === [])
            <p class="af-muted">{{ $ui->t('ui_connection_no_providers') }}</p>
        @else
            <form class="af-filters" method="get" action="{{ $ui->moduleUrl }}">
                <input type="hidden" name="tab" value="connections">
                <label>{{ $ui->t('ui_provider') }}
                    <select name="add">@foreach($data['providers'] as $p)<option value="{{ $p['provider'] }}">{{ $p['name'] }} ({{ $p['type'] }})</option>@endforeach</select>
                </label>
                <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_connection_add_start') }}</button>
            </form>
        @endif
    @endif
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
