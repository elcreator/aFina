{{-- The open decisions of the connection to tick. View data: $ui, $q (Tabs::setup()['questions']), $checked (setting ids). --}}
<fieldset style="border:0;padding:0;margin:0;flex-basis:100%">
    <legend class="af-small af-muted">{{ $ui->t('ui_questions_decisions') }}</legend>
    @foreach($q['decisions'] as $decision)
        <label class="af-check"><input type="checkbox" name="subjects[]" value="{{ $decision['subject'] }}" @checked(in_array($decision['subject'], $checked, true))> {{ $decision['topic'] }} <span class="af-badge">{{ $ui->t('ui_advice_state_' . $decision['state']) }}</span></label>
    @endforeach
</fieldset>
