{{-- E-mails aFina sent for other packages, read only. $mails: PackageMailLog::list(), null before the migration. --}}
<h2 id="af-package-mails">{{ $ui->t('ui_mail_packages') }}</h2>
<p class="af-note">{{ $ui->t('ui_mail_packages_note') }}</p>
@if($mails === null)
    <p class="af-alert af-warn">{{ $ui->t('ui_mail_not_installed') }}</p>
@else
    <form class="af-filters" method="get" action="{{ $ui->moduleUrl }}#af-package-mails">
        <input type="hidden" name="tab" value="email">
        <label>{{ $ui->t('ui_mail_package') }}
            <select name="mails_package"><option value="">{{ $ui->t('ui_all') }}</option>
                @foreach($mails['packages'] as $package)<option value="{{ $package }}" @selected(($filters['mails_package'] ?? '') === $package)>{{ $package }}</option>@endforeach
            </select>
        </label>
        <label>{{ $ui->t('ui_mail_order_or_reference') }}<input type="text" name="mails_order" value="{{ $filters['mails_order'] ?? '' }}" maxlength="191"></label>
        <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_filter') }}</button>
        <a href="{{ $ui->url(['tab' => 'email']) }}#af-package-mails">{{ $ui->t('ui_reset') }}</a>
    </form>
    <p class="af-muted">{{ $ui->t('ui_found', ['n' => $mails['total']]) }}</p>
    @if($mails['emails'] !== [])
        <div class="af-wrap"><table class="af-table">
            <thead><tr>
                <th>{{ $ui->t('ui_time') }}</th><th>{{ $ui->t('ui_mail_package') }}</th><th>{{ $ui->t('ui_mail_kind') }}</th>
                <th>{{ $ui->t('ui_mail_order_or_reference') }}</th><th>{{ $ui->t('ui_mail_to') }}</th><th>{{ $ui->t('ui_status') }}</th>
            </tr></thead>
            <tbody>
            @foreach($mails['emails'] as $m)
                <tr>
                    <td class="af-small">{{ $ui->time($m['at']) }}@if($m['zone'] !== null)<br><span class="af-muted">{{ $m['zone'] }}</span>@endif</td>
                    <td>{{ $m['package'] }}<div class="af-small af-muted">{{ $envName($m['environment']) }}</div></td>
                    <td>{{ $m['kind'] }}</td>
                    <td>{{ $m['order'] }}@if($m['reference'] !== null)<div class="af-small af-muted">{{ $ui->t('ui_mail_reference') }} <code>{{ $m['reference'] }}</code></div>@endif</td>
                    <td>{{ $m['to'] }}<div class="af-small"><span class="{{ $m['audience'] === 'operator' ? 'af-badge' : 'af-muted' }}">{{ $ui->t('ui_mail_audience_' . $m['audience']) }}</span></div></td>
                    <td><span class="af-badge {{ ['sent' => 'is-ok', 'failed' => 'is-bad', 'unconfirmed' => 'is-warn'][$m['status']] ?? '' }}">{{ $ui->t('ui_mail_status_' . $m['status']) }}</span>
                        @if($m['error_code'] !== null)<div class="af-small"><code>{{ $m['error_code'] }}</code></div>@endif</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    @endif
    @include('aFina::manager.partials.pager', ['page' => $mails['page'], 'more' => $mails['has_more'], 'param' => 'mails_page'])
@endif
