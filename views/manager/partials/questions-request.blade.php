{{--
    One request: its questions as the accountant sees them, what the owner can do with it, the answers and the event log. View
    data: $ui, $old, $oldSubjects, $q (Tabs::setup()['questions']), $request (QuestionnaireAdmin::show()), $title (of the connection).
--}}
@php
    $asked = array_column($request['questions'], 'subject');
    $topics = array_combine($asked, array_map(static fn ($x) => $ui->label($x['topic'], $x['params']), $request['questions']));
    $manages = $request['can_manage'];
    $open = $request['state'] !== 'revoked';
    $draft = $request['state'] === 'draft';
@endphp
<section class="af-panel" data-open-request="{{ $request['id'] }}" data-state="{{ $request['state'] }}">
    <h3 style="margin-top:0"><span class="af-badge">{{ $ui->t('ui_questions_state_' . $request['state']) }}</span> {{ $title }}@if($manages) · {{ $request['recipient'] }}@endif</h3>
    <p class="af-small af-muted">{{ $ui->t('ui_questions_ref', ['id' => $request['id'], 'revision' => $request['revision']]) }}@if($request['expires_at'] !== null && !$draft) · {{ $ui->t('ui_questions_expires') }}: {{ $ui->time($request['expires_at']) }}@endif</p>
    <p class="af-small">{{ $ui->t('ui_questions_state_note_' . $request['state']) }} <a href="{{ $ui->url(['request' => null]) }}#af-questions">{{ $ui->t('ui_questions_close') }}</a></p>
    @if($request['effective'] !== null)<p>{{ $ui->t('ui_questions_effective', ['date' => $request['effective']['date'], 'zone' => $request['effective']['time_zone']]) }}</p>@endif

    <details class="af-act" @if($draft) open @endif><summary>{{ $ui->t('ui_questions_as_seen') }}</summary>
        @foreach($request['questions'] as $question)
            @include('aFina::manager.partials.question', ['question' => $question])
        @endforeach
    </details>

    @if($manages && $draft)
        <form class="af-form" method="post" action="{{ $ui->action('setup/questions/share') }}">
            @include('aFina::manager.partials.form')
            <input type="hidden" name="id" value="{{ $request['id'] }}">
            <input type="hidden" name="hash" value="{{ $request['hash'] }}">
            <label>{{ $ui->t('ui_questions_last_day') }}<input type="date" name="expires_on" required min="{{ $q['today'] }}" max="{{ $q['last_day'] }}" value="{{ $q['default_day'] }}"></label>
            <button type="submit" class="af-btn">{{ $ui->t('ui_questions_share') }}</button>
            <span class="af-small af-muted">{{ $ui->t('ui_questions_share_note') }}</span>
        </form>
    @endif
    @if($manages && $request['state'] === 'shared')
        <form class="af-form" method="post" action="{{ $ui->action('setup/questions/print') }}" target="_blank">
            @include('aFina::manager.partials.form')
            <input type="hidden" name="id" value="{{ $request['id'] }}">
            <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_questions_print') }}</button>
        </form>
    @endif
    @if($manages && $open)
        <details class="af-act"><summary>{{ $ui->t('ui_questions_edit') }}</summary>
            @if($q['decisions'] === [])
                <p class="af-muted">{{ $ui->t('ui_questions_no_decisions') }}</p>
            @else
                <form class="af-form" method="post" action="{{ $ui->action('setup/questions/edit') }}">
                    @include('aFina::manager.partials.form')
                    <input type="hidden" name="id" value="{{ $request['id'] }}">
                    <p class="af-small">{{ $ui->t('ui_questions_edit_note') }}</p>
                    @include('aFina::manager.partials.questions-subjects', ['checked' => $asked])
                    @include('aFina::manager.partials.setting-date', ['date' => $request['effective'] === null ? [] : ['effective_on' => $request['effective']['date'], 'time_zone' => $request['effective']['time_zone']]])
                    <label>{{ $ui->t('ui_questions_edit_reason') }}<input type="text" name="reason" maxlength="500"></label>
                    <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_questions_edit_button') }}</button>
                </form>
            @endif
        </details>
        <details class="af-act"><summary>{{ $ui->t('ui_questions_revoke') }}</summary>
            <form class="af-form" method="post" action="{{ $ui->action('setup/questions/revoke') }}">
                @include('aFina::manager.partials.form')
                <input type="hidden" name="id" value="{{ $request['id'] }}">
                <p class="af-small">{{ $ui->t('ui_questions_revoke_note') }}</p>
                <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                <button type="submit" class="af-btn is-danger">{{ $ui->t('ui_questions_revoke') }}</button>
            </form>
        </details>
    @endif

    <h3>{{ $ui->t('ui_questions_answers') }}</h3>
    @forelse($request['answers'] as $answer)
        @include('aFina::manager.partials.questions-answer', ['answer' => $answer, 'topic' => $topics[$answer['subject']] ?? $answer['subject']])
    @empty
        <p class="af-muted">{{ $ui->t('ui_questions_no_answers') }}</p>
    @endforelse

    @if($request['can_offline'])
        <h3>{{ $ui->t('ui_questions_offline') }}</h3>
        <p class="af-small">{{ $ui->t('ui_questions_offline_note') }}</p>
        @foreach($request['questions'] as $question)
            @php($kept = isset($old['respondent']) && ($old['subject'] ?? '') === $question['subject'] ? $old : [])
            <details class="af-act" @if($kept !== []) open @endif><summary>{{ $topics[$question['subject']] }}</summary>
                <form class="af-form" method="post" action="{{ $ui->action('setup/questions/offline') }}">
                    @include('aFina::manager.partials.form')
                    <input type="hidden" name="id" value="{{ $request['id'] }}">
                    <input type="hidden" name="revision" value="{{ $request['revision'] }}">
                    <input type="hidden" name="subject" value="{{ $question['subject'] }}">
                    <label>{{ $ui->t('ui_questions_respondent') }}<input type="text" name="respondent" required maxlength="191" value="{{ $kept['respondent'] ?? '' }}"></label>
                    <label>{{ $ui->t('ui_questions_answered_on') }}<input type="date" name="answered_on" required max="{{ $q['today'] }}" value="{{ $kept['answered_on'] ?? '' }}"></label>
                    <label>{{ $ui->t('ui_questions_explanation') }}<textarea name="explanation" required maxlength="2000" rows="3" cols="50">{{ $kept['explanation'] ?? '' }}</textarea></label>
                    @if($question['choices'] !== [])
                        <label>{{ $ui->t('ui_questions_value') }}
                            <select name="value"><option value="">{{ $ui->t('ui_questions_value_none') }}</option>
                                @foreach($question['choices'] as $value => $text)<option value="{{ $value }}" @selected(($kept['value'] ?? '') === (string) $value)>{{ in_array((string) $value, ['0', '1'], true) ? '' : $value . ': ' }}{{ $text }}</option>@endforeach
                            </select></label>
                    @elseif(str_starts_with($question['subject'], 'connection:'))
                        <label>{{ $ui->t('ui_questions_value') }}<input type="text" name="value" value="{{ $kept['value'] ?? '' }}" placeholder="{{ $ui->t('ui_questions_value_none') }}"></label>
                        <label class="af-check"><input type="checkbox" name="json" value="1" @checked(isset($kept['json']))> {{ $ui->t('ui_value_json') }}</label>
                    @endif
                    <label>{{ $ui->t('ui_advice_evidence_field') }}<input type="text" name="evidence" maxlength="500" placeholder="{{ $ui->t('ui_advice_evidence_hint') }}" value="{{ $kept['evidence'] ?? '' }}"></label>
                    <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_questions_offline_button') }}</button>
                </form>
            </details>
        @endforeach
    @endif

    <h3>{{ $ui->t('ui_questions_log') }}</h3>
    <div class="af-wrap"><table class="af-table" data-questions-log>
        <thead><tr><th>{{ $ui->t('ui_questions_log_time') }}</th><th>{{ $ui->t('ui_questions_log_event') }}</th><th>{{ $ui->t('ui_questions_log_revision') }}</th>@if($manages)<th>{{ $ui->t('ui_questions_log_actor') }}</th><th>{{ $ui->t('ui_reason') }}</th>@endif</tr></thead>
        <tbody>
        @foreach($request['events'] as $event)
            <tr data-event="{{ $event['event'] }}">
                <td>{{ $ui->time($event['at']) }}</td>
                <td>{{ $ui->t('ui_questions_event_' . $event['event']) }}@if($event['answer'] !== null) <a href="#af-answer-{{ $event['answer'] }}">#{{ $event['answer'] }}</a>@endif</td>
                <td class="num">{{ $event['revision'] }}</td>
                @if($manages)<td><code>{{ $event['actor'] }}</code></td><td class="af-small">{{ $event['reason'] }}</td>@endif
            </tr>
        @endforeach
        </tbody>
    </table></div>
</section>
