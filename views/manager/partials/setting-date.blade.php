{{--
    The optional business day a change of settings starts on, and the time zone of the business that day is counted in.
    Never filled in from the server: the owner names it. View data: $ui, optional $date (effective_on, time_zone).
--}}
@php($date ??= [])
<details class="af-act"><summary>{{ $ui->t('ui_set_start_on') }}</summary>
    <p class="af-small">{{ $ui->t('ui_set_start_hint') }}</p>
    <label>{{ $ui->t('ui_set_start_day') }}<input type="date" name="effective_on" value="{{ $date['effective_on'] ?? '' }}"></label>
    <label>{{ $ui->t('ui_set_time_zone') }}<input type="text" name="time_zone" value="{{ $date['time_zone'] ?? '' }}" maxlength="64" placeholder="Europe/Bratislava"></label>
</details>
