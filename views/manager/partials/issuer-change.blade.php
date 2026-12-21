{{--
    The end of every form that changes the rules: what the change leaves out when it was refused for that, a later date,
    the preview of the change when one was asked for, the reason and the button. View data: $ui, $data, $action, $refused (this form was just refused), $failure, $old,
    $confirm (text key or null), $button (text key), $tone.
--}}
@php
    $warnings = $refused ? ($failure?->extra['issuer_warnings'] ?? null) : null;
    $preview = $refused ? ($failure?->extra['issuer_preview'] ?? null) : null;
    $planned = $refused ? (string) ($old['effective_on'] ?? '') : '';
@endphp
@include('aFina::manager.partials.form')
<input type="hidden" name="environment" value="{{ $data['environment'] }}">
<input type="hidden" name="action" value="{{ $action }}">
<input type="hidden" name="expected_revision" value="{{ $data['revision'] }}">
@if($warnings !== null)
    <div class="af-alert af-warn" role="alert">
        @include('aFina::manager.partials.issuer-warnings', ['warnings' => $warnings, 'accept' => true])
    </div>
@endif
@if($action !== 'copy')
    {{-- A later date goes through a preview; so does a change taken back. --}}
    <details class="af-act" @if($planned !== '') open @endif><summary>{{ $ui->t('ui_issuer_plan') }}</summary>
        <label>{{ $ui->t('ui_issuer_effective_on') }}<input type="date" name="effective_on" value="{{ $planned }}"></label>
        <label>{{ $ui->t('ui_issuer_time_zone') }}<input type="text" name="time_zone" maxlength="64" placeholder="Europe/Bratislava" value="{{ $refused ? $old['time_zone'] ?? '' : '' }}"></label>
        <p class="af-small">{{ $ui->t('ui_issuer_plan_note') }}</p>
    </details>
@endif
@if($preview !== null)
    <div class="af-alert af-info" role="status">
        <strong>{{ $ui->t('ui_issuer_preview_title') }}</strong>
        <p>{{ $preview['effective'] === null ? $ui->t('ui_issuer_preview_now') : $ui->t('ui_issuer_preview_on', ['date' => $preview['effective']['date'], 'zone' => $preview['effective']['time_zone']]) }}</p>
        <p class="af-small"><strong>{{ $ui->t('ui_issuer_before') }}:</strong></p>
        @include('aFina::manager.partials.issuer-rule-list', ['rules' => $preview['before']])
        <p class="af-small"><strong>{{ $ui->t('ui_issuer_after') }}:</strong>@if($preview['to_config']) {{ $ui->t('ui_issuer_from_config') }}@endif</p>
        @include('aFina::manager.partials.issuer-rule-list', ['rules' => $preview['after']])
        <p class="af-small"><strong>{{ $ui->t('ui_issuer_preview_impact') }}:</strong></p>
        <ul class="af-small">
            @foreach($preview['impact'] as $impact)
                <li><span class="af-badge {{ $impact['effect'] === 'unknown' || $impact['effect'] === 'needs_review' ? 'is-warn' : '' }}">{{ $ui->t('ui_issuer_effect_' . $impact['effect']) }}</span>
                    {{ $ui->t(str_starts_with($impact['message'], 'aFina::global.') ? substr($impact['message'], 14) : $impact['message']) }}@if($impact['count'] !== null) ({{ $impact['count'] }})@endif</li>
            @endforeach
        </ul>
        @if($preview['warnings'] !== null)
            @include('aFina::manager.partials.issuer-warnings', ['warnings' => $preview['warnings'], 'accept' => false])
        @endif
        <input type="hidden" name="token" value="{{ $preview['token'] }}">
    </div>
@endif
<label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500" value="{{ $refused ? $old['reason'] ?? '' : '' }}"></label>
@if($confirm !== null)
    <label class="af-check"><input type="checkbox" name="confirm" value="1" required @checked($refused && isset($old['confirm']))> {{ $ui->t($confirm) }}</label>
@endif
@if($preview !== null)
    <button type="submit" class="af-btn {{ $tone }}">{{ $ui->t('ui_issuer_preview_confirm') }}</button>
@else
    <button type="submit" class="af-btn {{ $tone }}">{{ $ui->t($button) }}</button>
    @if($action !== 'copy')
        <button type="submit" name="preview" value="1" class="af-btn is-plain">{{ $ui->t('ui_issuer_preview') }}</button>
    @endif
@endif
