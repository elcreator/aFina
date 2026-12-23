{{--
    Questions to an accountant: the requests of the chosen connection, the open one, and the form for a new one. View data: $ui,
    $filters, $old, $oldSubjects, $q (Tabs::setup()['questions']), $connections (id => title).
--}}
<h2 id="af-questions">{{ $ui->t('ui_questions_title') }}</h2>
<p class="af-note">{{ $ui->t('ui_questions_intro') }}</p>
@if($q['request_failure'] !== null)
    <div class="af-alert af-error" role="alert">{{ $q['request_failure']->getMessage() }}</div>
@endif
@if($q['requests'] === [])
    <p class="af-muted">{{ $ui->t('ui_questions_none') }}</p>
@else
    <div class="af-wrap"><table class="af-table">
        <thead><tr><th>{{ $ui->t('ui_questions_state') }}</th><th>{{ $ui->t('ui_setup_connection') }}</th>@if($q['can_manage'])<th>{{ $ui->t('ui_questions_recipient') }}</th>@endif<th>{{ $ui->t('ui_questions_expires') }}</th><th>{{ $ui->t('ui_questions_count') }}</th><th>{{ $ui->t('ui_questions_answers') }}</th><th></th></tr></thead>
        <tbody>
        @foreach($q['requests'] as $row)
            <tr data-request="{{ $row['id'] }}" data-request-state="{{ $row['state'] }}">
                <td><span class="af-badge {{ $row['state'] === 'shared' ? 'is-ok' : '' }}">{{ $ui->t('ui_questions_state_' . $row['state']) }}</span></td>
                <td>{{ $connections[$row['connection_id']] ?? $ui->t('ui_questions_connection_gone') }}</td>
                @if($q['can_manage'])<td>{{ $row['recipient'] }} <span class="af-small af-muted">#{{ $row['recipient_user_id'] }}</span></td>@endif
                <td>{{ $row['expires_at'] === null ? '' : $ui->time($row['expires_at']) }}</td>
                <td class="num">{{ $row['questions'] }}</td>
                <td>{{ $ui->t('ui_questions_answers_count', ['received' => $row['answers']['received'], 'waiting' => $row['answers']['waiting']]) }}</td>
                <td><a href="{{ $ui->url(['request' => $row['id']]) }}#af-questions">{{ $ui->t('ui_setup_open') }}</a></td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
@endif

@if($q['request'] !== null)
    @include('aFina::manager.partials.questions-request', ['request' => $q['request'], 'title' => $connections[$q['connection']] ?? $ui->t('ui_questions_connection_gone')])
@elseif($q['can_manage'])
    @if($q['connection'] === '')
        <p class="af-muted">{{ $ui->t('ui_questions_choose') }}</p>
    @elseif($q['decisions'] === [])
        <p class="af-muted">{{ $ui->t('ui_questions_no_decisions') }}</p>
    @else
        <details class="af-act" @if(isset($old['recipient_user_id'])) open @endif><summary>{{ $ui->t('ui_questions_draft') }}</summary>
            <form class="af-form" method="post" action="{{ $ui->action('setup/questions/draft') }}">
                @include('aFina::manager.partials.form')
                <input type="hidden" name="connection" value="{{ $q['connection'] }}">
                <p class="af-small">{{ $ui->t('ui_questions_draft_note') }}</p>
                @include('aFina::manager.partials.questions-subjects', ['checked' => $oldSubjects])
                <label>{{ $ui->t('ui_questions_recipient_name') }}<input type="text" name="recipient" maxlength="191" required value="{{ $old['recipient'] ?? '' }}"></label>
                <label>{{ $ui->t('ui_questions_recipient_id') }}<input type="number" name="recipient_user_id" min="1" required value="{{ $old['recipient_user_id'] ?? '' }}"></label>
                @include('aFina::manager.partials.setting-date', ['date' => isset($old['recipient_user_id']) ? $old : []])
                <button type="submit" class="af-btn">{{ $ui->t('ui_questions_draft_button') }}</button>
            </form>
        </details>
    @endif
@endif
