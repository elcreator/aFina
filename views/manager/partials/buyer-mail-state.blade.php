{{-- How one e-mail to a buyer ended. $m: a view of BuyerMailLog. --}}
@php($tone = ['sent' => 'is-ok', 'failed' => 'is-bad', 'unconfirmed' => 'is-warn'][$m['status']] ?? '')
{{ $ui->t('ui_mail_purpose_' . $m['purpose']) }} <span class="af-badge {{ $tone }}">{{ $ui->t('ui_mail_status_' . $m['status']) }}</span> {{ $ui->time($m['at']) }}@if($m['zone'] !== null) ({{ $m['zone'] }})@endif
