{{-- Professional review of the decisions, apart from the checks. View data: $ui, $canManage, $advice (Admin\SetupAdmin::report()['advice']). --}}
<h2>{{ $ui->t('ui_advice_title') }}</h2>
<p class="af-note">{{ $ui->t('ui_advice_intro') }}</p>
@include('aFina::manager.partials.advice-counts', ['counts' => $advice['counts'], 'known' => $advice['known']])
@forelse($advice['rows'] as $a)
    <section class="af-panel" data-advice="{{ $a['subject'] }}" data-advice-state="{{ $a['state'] }}">
        <h3 style="margin-top:0"><span class="af-badge {{ $a['state'] === 'due' ? 'is-warn' : '' }}">{{ $ui->t('ui_advice_state_' . $a['state']) }}</span> {{ $a['topic'] }}</h3>
        <p class="af-small af-muted">{{ $a['title'] !== '' ? $a['title'] . ' · ' : '' }}{{ $ui->t($a['open'] === null ? 'ui_advice_open_unknown' : ($a['open'] ? 'ui_advice_open' : 'ui_advice_not_open')) }}</p>
        <ul style="margin:.3rem 0">
            @if($a['recorded_at'] === null)
                <li>{{ $ui->t('ui_advice_unverified') }}</li>
            @else
                @if($a['state'] === 'due')
                    <li>{{ $ui->t($a['due'] === 'date' ? 'ui_advice_due_date' : 'ui_advice_due_changed', ['was' => $ui->t('ui_advice_state_' . $a['recorded'])]) }}</li>
                @endif
                @if($a['on'] !== null)<li>{{ $ui->t(($a['recorded'] ?? $a['state']) === 'awaiting_response' ? 'ui_advice_asked_on' : 'ui_advice_advised_on', ['date' => $a['on']]) }}</li>@endif
                @if(($a['recorded'] ?? $a['state']) !== 'awaiting_response')
                    <li>{{ array_key_exists('adviser', $a) ? ($a['adviser'] === null ? $ui->t('ui_advice_adviser_none') : $ui->t('ui_advice_adviser', ['name' => $a['adviser']])) : $ui->t($a['adviser_named'] ? 'ui_advice_adviser_named' : 'ui_advice_adviser_none') }}</li>
                    <li>{{ array_key_exists('evidence', $a) && $a['evidence'] !== null ? $ui->t('ui_advice_evidence', ['text' => $a['evidence']]) : $ui->t($a['has_evidence'] ? 'ui_advice_evidence_given' : 'ui_advice_evidence_none') }}</li>
                    @if(!empty($a['note']))<li>{{ $ui->t('ui_advice_note', ['text' => $a['note']]) }}</li>@endif
                @endif
                @if($a['review_by'] !== null)<li>{{ $ui->t('ui_advice_review_by', ['date' => $a['review_by']]) }}</li>@endif
            @endif
            <li>{{ $ui->t('ui_advice_ask', ['who' => $ui->t('ui_setup_who_' . $a['who'])]) }}
                @if(isset($a['link']['url']))
                    <a href="{{ $a['link']['url'] }}" target="_blank" rel="noopener noreferrer">{{ $ui->t('ui_setup_open_outside') }}</a>
                @elseif($a['link'] !== null)
                    <a href="{{ $ui->url(['tab' => $a['link']['tab']] + $a['link']['query']) }}{{ $a['link']['fragment'] === '' ? '' : '#' . $a['link']['fragment'] }}">{{ $ui->t('ui_setup_open') }}</a>
                @endif
            </li>
        </ul>
        @if($a['guide'] !== null)
            @include('aFina::manager.partials.setting-help', ['guide' => $a['guide']])
        @endif
        @if($a['recorded_at'] !== null)
            <p class="af-small af-muted">{{ isset($a['recorded_by']) ? $ui->t('ui_advice_recorded', ['time' => $ui->time($a['recorded_at']), 'by' => $a['recorded_by']]) : $ui->t('ui_advice_recorded_viewer', ['time' => $ui->time($a['recorded_at'])]) }}</p>
        @endif
        @if($advice['can_record'])
            <details class="af-act"><summary>{{ $ui->t('ui_advice_record') }}</summary>
                <form class="af-form" method="post" action="{{ $ui->action('setup/advice') }}">
                    @include('aFina::manager.partials.form')
                    <input type="hidden" name="subject" value="{{ $a['subject'] }}">
                    <input type="hidden" name="connection" value="{{ $a['connection_id'] }}">
                    <p class="af-small">{{ $ui->t('ui_advice_form_note') }}</p>
                    <label>{{ $ui->t('ui_advice_answer') }}
                        <select name="answer">
                            @foreach(['asked', 'advised', ...($a['recorded_at'] !== null ? ['withdraw'] : [])] as $answer)<option value="{{ $answer }}">{{ $ui->t('ui_advice_answer_' . $answer) }}</option>@endforeach
                        </select></label>
                    <label>{{ $ui->t('ui_advice_on') }}<input type="date" name="on"></label>
                    <label>{{ $ui->t('ui_advice_adviser_field') }}<input type="text" name="adviser" maxlength="191"></label>
                    <label>{{ $ui->t('ui_advice_evidence_field') }}<input type="text" name="evidence" maxlength="500" placeholder="{{ $ui->t('ui_advice_evidence_hint') }}"></label>
                    <label>{{ $ui->t('ui_advice_note_field') }}<input type="text" name="note" maxlength="500"></label>
                    <label>{{ $ui->t('ui_advice_review_by_field') }}<input type="date" name="review_by"></label>
                    <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_advice_confirm') }}</label>
                    <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_advice_record') }}</button>
                </form>
            </details>
        @endif
    </section>
@empty
    <p class="af-muted">{{ $ui->t($advice['known'] ? 'ui_advice_none' : 'ui_advice_none_known') }}</p>
@endforelse
