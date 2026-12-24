{{-- The end of a decision about a correction: the note, which may stay empty, and the confirmation with the amounts. --}}
<label>{{ $ui->t('ui_correction_note') }}<input type="text" name="reason" maxlength="500"></label>
<label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $text }}</label>
<button type="submit" class="af-btn">{{ $ui->t($button) }}</button>
