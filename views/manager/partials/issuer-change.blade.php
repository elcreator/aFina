{{--
    The end of every form that changes the rules: what the change leaves out when it was refused for that, the reason
    and the button. View data: $ui, $data, $action, $refused (this form was just refused), $failure, $old,
    $confirm (text key or null), $button (text key), $tone.
--}}
@php($warnings = $refused ? ($failure?->extra['issuer_warnings'] ?? null) : null)
@include('aFina::manager.partials.form')
<input type="hidden" name="environment" value="{{ $data['environment'] }}">
<input type="hidden" name="action" value="{{ $action }}">
<input type="hidden" name="expected_revision" value="{{ $data['revision'] }}">
@if($warnings !== null)
    <div class="af-alert af-warn" role="alert">
        <strong>{{ $ui->t('ui_issuer_warn_title') }}</strong>
        @if($warnings['empty'])
            <p>{{ $ui->t('ui_issuer_warn_empty') }}</p>
        @else
            @include('aFina::manager.partials.issuer-gaps', ['gaps' => $warnings['gaps']])
        @endif
        @foreach($warnings['unreached'] as $n)
            <p>{{ $ui->t('ui_issuer_warn_unreached', ['n' => $n]) }}</p>
        @endforeach
        <label class="af-check"><input type="checkbox" name="accept_warnings" value="1" required> {{ $ui->t('ui_issuer_warn_accept') }}</label>
    </div>
@endif
<label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500" value="{{ $refused ? $old['reason'] ?? '' : '' }}"></label>
@if($confirm !== null)
    <label class="af-check"><input type="checkbox" name="confirm" value="1" required @checked($refused && isset($old['confirm']))> {{ $ui->t($confirm) }}</label>
@endif
<button type="submit" class="af-btn {{ $tone }}">{{ $ui->t($button) }}</button>
