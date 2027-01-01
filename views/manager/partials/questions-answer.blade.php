{{--
    One answer with where it stands and the review forms. Applying the value and recording only the advice are separate forms.
    View data: $ui, $request (QuestionnaireAdmin::show()), $answer (one of its answers), $topic.
--}}
@php
    $badge = ['submitted' => 'is-warn', 'accepted' => 'is-ok', 'applied' => 'is-ok', 'planned' => 'is-ok'][$answer['status']] ?? '';
    $hold = $answer['hold'] ?? null;
    $preview = $answer['preview'] ?? null;
    $finish = $hold['changed'] ?? false;
@endphp
<div class="af-card" id="af-answer-{{ $answer['id'] }}" data-answer="{{ $answer['id'] }}" data-answer-status="{{ $answer['status'] }}" style="margin:.6rem 0">
    <h3><span class="af-badge {{ $badge }}">{{ $ui->t('ui_questions_answer_' . $answer['status']) }}</span> {{ $topic }} <span class="af-small af-muted">#{{ $answer['id'] }}</span></h3>
    <p class="af-small af-muted">{{ $ui->t('ui_questions_source_' . $answer['source']) }} · {{ $answer['answered_on'] }} · {{ $ui->t('ui_questions_log_revision') }} {{ $answer['revision'] }}@if($request['can_manage']) · {{ $answer['respondent'] }}@endif</p>
    @if(!$request['can_manage'])
        <p class="af-small">{{ $ui->t($answer['proposes'] ? 'ui_questions_proposes' : 'ui_questions_proposes_none') }}</p>
    @else
        <p style="white-space:pre-line">{{ $answer['explanation'] }}</p>
        @if($answer['evidence'] !== null)<p class="af-small">{{ $ui->t('ui_advice_evidence', ['text' => $answer['evidence']]) }}</p>@endif
        <p>@if($answer['proposes']){{ $ui->t('ui_questions_proposed') }}: <code>{{ $ui->json($answer['proposed']) }}</code>@else{{ $ui->t('ui_questions_proposes_none') }}@endif</p>
        @if($answer['review'] !== null)
            <p class="af-small">{{ $ui->t($answer['review']['reason'] === null ? 'ui_questions_reviewed_no_reason' : 'ui_questions_reviewed', ['time' => $ui->time($answer['review']['at']), 'by' => $answer['review']['actor'], 'reason' => (string) $answer['review']['reason']]) }}
                @if($answer['review']['change'] !== null)<a href="{{ $ui->url(['tab' => 'settings', 'change' => $answer['review']['change']]) }}">{{ $ui->t('ui_questions_change', ['id' => $answer['review']['change']]) }}</a>@endif</p>
        @endif
        @if($answer['late_change'] !== null)
            <p class="af-alert af-warn">{{ $ui->t('ui_questions_late_change') }} <a href="{{ $ui->url(['tab' => 'settings', 'change' => $answer['late_change']]) }}">{{ $ui->t('ui_questions_change', ['id' => $answer['late_change']]) }}</a></p>
        @endif
        @if($answer['disagreed'])
            <p class="af-alert af-warn" data-disagreed>{{ $ui->t('ui_questions_disagreed') }}</p>
        @endif
        @if($answer['own'])
            <p class="af-alert af-info">{{ $ui->t('questionnaire_own_answer') }}</p>
        @elseif($hold['active'] ?? false)
            <p class="af-alert af-warn" role="status" data-hold>{{ $ui->t($finish ? 'questionnaire_held_changed' : 'questionnaire_held', ['time' => substr($hold['until'], 11, 5)]) }}</p>
        @elseif($hold !== null)
            <p class="af-alert af-warn" role="status" data-hold>{{ $ui->t($finish ? 'ui_questions_finish' : 'ui_questions_again') }}</p>
        @endif

        @if($answer['can_accept'])
            @if($answer['preview_error'] !== null)
                <p class="af-alert af-error" role="alert">{{ $answer['preview_error'] }}</p>
            @elseif($preview !== null)
                <h4>{{ $ui->t('ui_questions_preview') }}</h4>
                <p><strong>{{ $preview['effective'] !== null ? $ui->t('ui_set_when_on', ['date' => $preview['effective']['date'], 'zone' => $preview['effective']['time_zone']]) : $ui->t('ui_set_when_now') }}</strong></p>
                @include('aFina::manager.partials.setting-preview-items', ['items' => $preview['items']])
                @if($preview['applicable'])
                    <form class="af-form" method="post" action="{{ $ui->action('setup/questions/accept') }}" data-review="apply">
                        @include('aFina::manager.partials.form')
                        <input type="hidden" name="answer" value="{{ $answer['id'] }}">
                        <input type="hidden" name="apply" value="1">
                        <input type="hidden" name="token" value="{{ $preview['token'] }}">
                        <p class="af-small af-muted">{{ $ui->t('ui_set_stores_only') }}</p>
                        <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                        <button type="submit" class="af-btn">{{ $ui->t($preview['effective'] !== null ? 'ui_questions_accept_plan' : 'ui_questions_accept_apply') }}</button>
                    </form>
                @else
                    <p class="af-muted">{{ $ui->t('ui_set_nothing_to_confirm') }}</p>
                @endif
            @endif
            <form class="af-form" method="post" action="{{ $ui->action('setup/questions/accept') }}" data-review="{{ $finish ? 'finish' : 'advice' }}">
                @include('aFina::manager.partials.form')
                <input type="hidden" name="answer" value="{{ $answer['id'] }}">
                <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                <button type="submit" class="af-btn is-plain">{{ $ui->t($finish ? 'ui_questions_accept_finish' : 'ui_questions_accept_advice') }}</button>
                @if(!$finish)<span class="af-small af-muted">{{ $ui->t('ui_questions_accept_advice_note') }}</span>@endif
            </form>
        @endif
        @if($answer['can_reject'])
            <form class="af-form" method="post" action="{{ $ui->action('setup/questions/reject') }}" data-review="reject">
                @include('aFina::manager.partials.form')
                <input type="hidden" name="answer" value="{{ $answer['id'] }}">
                <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                <button type="submit" class="af-btn is-danger">{{ $ui->t('ui_questions_reject') }}</button>
            </form>
        @endif

        @if($answer['undo_error'] !== null)
            <p class="af-alert af-error" role="alert">{{ $answer['undo_error'] }}</p>
        @elseif(($undo = $answer['undo']) !== null)
            @php($sent = (string) ($old['answer'] ?? '') === (string) $answer['id'])
            <details class="af-act" data-undo="{{ $undo['blocked'] ? 'blocked' : $undo['mode'] }}" @if($sent) open @endif><summary>{{ $ui->t('ui_questions_undo') }}</summary>
                <p class="af-alert {{ $undo['blocked'] ? 'af-warn' : 'af-info' }}">{{ $undo['notice'] }}
                    <a href="{{ $ui->url(['tab' => 'settings', 'change' => $undo['change']]) }}">{{ $ui->t('ui_questions_change', ['id' => $undo['change']]) }}</a>
                    @if($undo['blocked'] && $undo['later']['change'] !== null) · <a href="{{ $ui->url(['tab' => 'settings', 'change' => $undo['later']['change']]) }}">{{ $ui->t('ui_questions_change', ['id' => $undo['later']['change']]) }}</a>@endif</p>
                @if(!$undo['blocked'])
                    @if($undo['preview'] !== null)
                        @include('aFina::manager.partials.setting-preview-items', ['items' => $undo['preview']['items']])
                    @endif
                    <form class="af-form" method="post" action="{{ $ui->action('setup/questions/undo') }}" data-review="undo">
                        @include('aFina::manager.partials.form')
                        <input type="hidden" name="answer" value="{{ $answer['id'] }}">
                        <input type="hidden" name="token" value="{{ $undo['token'] }}">
                        <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500" value="{{ $sent ? ($old['reason'] ?? '') : '' }}"></label>
                        <button type="submit" class="af-btn is-danger">{{ $ui->t('ui_questions_undo') }}</button>
                    </form>
                @endif
            </details>
        @endif
        @if($answer['can_disagree'])
            <details class="af-act"><summary>{{ $ui->t('ui_questions_disagree') }}</summary>
                <form class="af-form" method="post" action="{{ $ui->action('setup/questions/disagree') }}" data-review="disagree">
                    @include('aFina::manager.partials.form')
                    <input type="hidden" name="answer" value="{{ $answer['id'] }}">
                    <p class="af-small">{{ $ui->t('ui_questions_disagree_note') }}</p>
                    <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                    <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_questions_disagree') }}</button>
                </form>
            </details>
        @endif
    @endif
</div>
