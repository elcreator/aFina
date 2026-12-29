{{-- The log of e-mails to buyers with "send again". $log: BuyerMailLog::list(), or null with $data['log_failure']. --}}
<h2 id="af-mail-log">{{ $ui->t('ui_mail_log') }}</h2>
<p class="af-note">{{ $ui->t('ui_mail_log_note') }}</p>
@php($option = fn (string $field, string $value, string $text) => '<option value="' . e($value) . '"' . (($filters[$field] ?? '') === $value ? ' selected' : '') . '>' . e($text) . '</option>')
<form class="af-filters" method="get" action="{{ $ui->moduleUrl }}#af-mail-log">
    <input type="hidden" name="tab" value="email">
    <label>{{ $ui->t('ui_order') }}<input type="text" name="log_order" value="{{ $filters['log_order'] ?? '' }}" maxlength="191"></label>
    <label>{{ $ui->t('ui_mail_document') }}<input type="text" name="log_document" value="{{ $filters['log_document'] ?? '' }}" maxlength="191"></label>
    <label>{{ $ui->t('ui_mail_purpose') }}
        <select name="log_purpose"><option value="">{{ $ui->t('ui_all') }}</option>
            @foreach(array_keys($data['purposes']['live']) as $purpose){!! $option('log_purpose', $purpose, $purposeName($purpose)) !!}@endforeach
        </select>
    </label>
    <label>{{ $ui->t('ui_status') }}
        <select name="log_status"><option value="">{{ $ui->t('ui_all') }}</option>
            @foreach(\Elcreator\aFina\Admin\BuyerMailLog::STATUSES as $status){!! $option('log_status', $status, $ui->t('ui_mail_status_' . $status)) !!}@endforeach
        </select>
    </label>
    <label>{{ $ui->t('ui_mail_environment') }}
        <select name="log_environment"><option value="">{{ $ui->t('ui_all') }}</option>
            @foreach($data['environments'] as $environment){!! $option('log_environment', $environment, $envName($environment)) !!}@endforeach
        </select>
    </label>
    <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_filter') }}</button>
    <a href="{{ $ui->url(['tab' => 'email']) }}#af-mail-log">{{ $ui->t('ui_reset') }}</a>
</form>
@if(($data['log_failure'] ?? null) !== null)
    @php($problem = $ui->failure($data['log_failure']))
    <div class="af-alert af-error" role="alert"><strong>{{ $problem['title'] }}</strong> {{ $problem['detail'] }}</div>
@endif
@if($log !== null)
    <p class="af-muted">{{ $ui->t('ui_found', ['n' => $log['total']]) }}</p>
    @if($log['emails'] !== [])
        <div class="af-wrap"><table class="af-table">
            <thead><tr>
                <th>{{ $ui->t('ui_time') }}</th><th>{{ $ui->t('ui_order') }}</th><th>{{ $ui->t('ui_mail_purpose') }}</th>
                <th>{{ $ui->t('ui_mail_sender') }}</th><th>{{ $ui->t('ui_mail_to') }}</th><th>{{ $ui->t('ui_status') }}</th><th></th>
            </tr></thead>
            <tbody>
            @foreach($log['emails'] as $m)
                <tr>
                    <td class="af-small">{{ $ui->time($m['at']) }}@if($m['zone'] !== null)<br><span class="af-muted">{{ $m['zone'] }}</span>@endif</td>
                    <td>{{ $m['order'] }}<div class="af-small af-muted">{{ $envName($m['environment']) }}</div></td>
                    <td>{{ $purposeName($m['purpose']) }}
                        <div class="af-small af-muted">@if($m['document'] !== null)<a href="{{ $ui->url(['tab' => 'documents', 'order' => $m['order']]) }}">{{ $m['document']['number'] ?? $m['document']['id'] }}</a>@else{{ $ui->t('ui_mail_payment') }} <code>{{ $m['payment'] }}</code>@endif</div>
                    </td>
                    <td>{{ $m['sender'] === 'afina' ? $ui->t('ui_mail_sender_afina') : ($m['sender'] ?? $ui->t('ui_mail_sender_none')) }}</td>
                    <td>{{ $m['to'] }}</td>
                    <td><span class="af-badge {{ ['sent' => 'is-ok', 'failed' => 'is-bad', 'unconfirmed' => 'is-warn'][$m['status']] ?? '' }}">{{ $ui->t('ui_mail_status_' . $m['status']) }}</span>
                        <div class="af-small">{{ $m['reason_text'] }} @if($m['error_code'])<code>{{ $m['error_code'] }}</code>@endif</div>
                        @if($m['resend_by'] !== null)<div class="af-small af-muted">{{ $ui->t('ui_mail_again_by', ['actor' => $m['resend_by']]) }}</div>@endif
                        @if($m['sent_again'])<div class="af-small af-muted">{{ $ui->t('ui_mail_again_done') }}</div>@endif
                        @if($m['proposed'] !== null)<div class="af-small"><a href="{{ $ui->url(['tab' => 'reviews', 'source' => 'buyer_mail', 'case' => $m['id']]) }}">{{ $ui->t('ui_mail_again_proposed', ['actor' => $m['proposed']['by']]) }}</a></div>@endif
                    </td>
                    <td>
                        @if($canManage && $m['status'] === 'unconfirmed' && !$m['sent_again'])
                            <details class="af-act"><summary>{{ $ui->t('review_buyer_mail_was_sent') }}</summary>
                                <form class="af-form" method="post" action="{{ $ui->action('email/was-sent') }}">
                                    @include('aFina::manager.partials.form')
                                    <input type="hidden" name="mail" value="{{ $m['id'] }}">
                                    <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                                    <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_confirm_irreversible') }}</label>
                                    <button type="submit" class="af-btn">{{ $ui->t('review_buyer_mail_was_sent') }}</button>
                                </form>
                            </details>
                        @endif
                        @if($canManage && $m['can_send_again'])
                            <details class="af-act"><summary>{{ $ui->t('ui_mail_again') }}</summary>
                                <form class="af-form" method="post" action="{{ $ui->action('email/resend') }}">
                                    @include('aFina::manager.partials.form')
                                    <input type="hidden" name="mail" value="{{ $m['id'] }}">
                                    <p class="af-small">{{ $ui->t(\Elcreator\aFina\BuyerMail\BuyerMailReviews::warning($m['status'], $m['reason'])) }}</p>
                                    <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                                    <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_confirm_irreversible') }}</label>
                                    <button type="submit" class="af-btn">{{ $ui->t('ui_mail_again') }}</button>
                                </form>
                            </details>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
        @include('aFina::manager.partials.pager', ['page' => $log['page'], 'more' => $log['has_more']])
    @endif
@endif
