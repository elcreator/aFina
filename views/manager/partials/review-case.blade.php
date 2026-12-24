{{-- One review: its rows and details, both sides beside the agreed pair, the rows that differ, the decisions and the history. Needs $case. --}}
@php
    $item = $case['item'];
    $sides = ['local', 'agreed_local', 'agreed_external', 'external'];
    // Known to be empty is not the same as nothing there.
    $shown = static fn (?string $v) => $v === '' ? $ui->t('ui_review_value_empty') : $v ?? '-';
    $tones = ['changed' => 'is-warn', 'unknown' => 'is-warn', 'same' => 'is-ok'];
@endphp
@include('aFina::manager.partials.advice-notice')
<p><a href="{{ $ui->url(['case' => null, 'details_page' => null]) }}">{{ $ui->t('ui_review_back') }}</a></p>
<section class="af-card" style="margin-bottom:.75rem">
    <h3>{{ $item['title'] }} <span class="af-small af-muted">{{ $item['subject'] }}</span></h3>
    <p class="af-small">{{ $item['remedy'] }}</p>
    <p class="af-small af-muted"><code>{{ $item['code'] }}</code> {{ $ui->time($item['created_at']) }}@foreach(['external', 'organization', 'environment', 'checked_at', 'failure', 'note'] as $name)@isset($item['details'][$name]) {{ $name }}: {{ $item['details'][$name] }}@endisset @endforeach</p>
    @include('aFina::manager.partials.review-extras')
    @include('aFina::manager.partials.review-actions', ['source' => $case['source'], 'confirmAll' => $case['confirm_all_actions']])
</section>
@isset($case['table'])
<section class="af-card" style="margin-bottom:.75rem">
    @include('aFina::manager.partials.review-table', ['table' => $case['table']])
</section>
@endisset
@isset($case['details'])
<section class="af-card" style="margin-bottom:.75rem">
    <h3>{{ $ui->t('ui_review_details') }}</h3>
    <table class="af-table">
        <tbody>
        @foreach($case['details']['rows'] as $row)<tr><th scope="row">{{ $row['name'] }}</th><td>{{ $row['value'] }}</td></tr>@endforeach
        </tbody>
    </table>
    @include('aFina::manager.partials.pager', ['param' => 'details_page', 'page' => $case['details']['page'], 'more' => $case['details']['has_more']])
</section>
@endisset
{{-- a review of rows or details only has nothing to compare --}}
@if($case['fields'] !== [] || $case['can_reveal'] || $case['personal'] !== null || !(isset($case['table']) || isset($case['details'])))
<section class="af-card" style="margin-bottom:.75rem">
    <h3>{{ $ui->t('ui_review_compare') }}</h3>
    @if($case['personal'] !== null)
        <p class="af-small {{ $case['personal'] === 'shown' ? 'af-muted' : 'af-warn' }}">{{ $ui->t('ui_review_personal_' . $case['personal']) }}</p>
    @elseif($case['can_reveal'])
        <form class="af-form" method="post" action="{{ $ui->action('reviews/personal') }}">
            @include('aFina::manager.partials.form')
            <input type="hidden" name="source" value="{{ $case['source'] }}">
            <input type="hidden" name="case" value="{{ $item['id'] }}">
            <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_review_personal') }}</button>
            <span class="af-small af-muted">{{ $ui->t('ui_review_personal_note') }}</span>
        </form>
    @endif
    <table class="af-table">
        <thead><tr><th>{{ $ui->t('ui_review_field') }}</th>@foreach($sides as $side)<th>{{ $ui->t('ui_review_side_' . $side) }}</th>@endforeach</tr></thead>
        <tbody>
        @foreach($case['fields'] as $field)
            @isset($field['values'])
                <tr>
                    <td>{{ $field['field'] }} @if($field['differs'])<span class="af-badge is-warn">{{ $ui->t('ui_review_class_' . $field['status']) }}</span>@endif</td>
                    @foreach($sides as $side)<td>{{ $shown($field['values'][$side]) }}</td>@endforeach
                </tr>
            @endisset
        @endforeach
        </tbody>
    </table>
    @foreach($case['fields'] as $field)
        @isset($field['rows'])
            <h4>{{ $field['field'] }} @if($field['differs'])<span class="af-badge is-warn">{{ $ui->t('ui_review_class_' . $field['status']) }}</span>@endif</h4>
            <p class="af-small af-muted">{{ $ui->t('ui_review_rows_note', ['same' => $field['same_rows']]) }}</p>
            @foreach($field['rows'] as $row)
                <table class="af-table" style="margin-bottom:.5rem">
                    <thead><tr><th><span class="af-badge {{ $tones[$row['status']] ?? 'is-bad' }}">{{ $ui->t('ui_review_row_' . $row['status']) }}</span></th>@foreach(array_keys($row['cells']) as $column)<th>{{ $column }}</th>@endforeach</tr></thead>
                    <tbody>
                    @foreach($sides as $side)
                        <tr>
                            <td>{{ $ui->t('ui_review_side_' . $side) }}</td>
                            @foreach($row['cells'] as $cell)<td>@if($cell['status'] === 'changed')<strong>{{ $shown($cell[$side]) }}</strong>@else{{ $shown($cell[$side]) }}@endif</td>@endforeach
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endforeach
            @if($field['more_rows'] > 0)<p class="af-small af-muted">{{ $ui->t('ui_review_rows_more', ['n' => $field['more_rows']]) }}</p>@endif
        @endisset
    @endforeach
</section>
@endif
<section class="af-card">
    <h3>{{ $ui->t('ui_review_history') }}</h3>
    @if(!$case['written'])<p class="af-small af-muted">{{ $ui->t('ui_review_history_hidden') }}</p>@endif
    <table class="af-table">
        <thead><tr><th>{{ $ui->t('ui_review_revision') }}</th><th>{{ $ui->t('ui_review_created') }}</th><th>{{ $ui->t('ui_review_event') }}</th><th>{{ $ui->t('ui_review_actor') }}</th><th>{{ $ui->t('ui_reason') }}</th></tr></thead>
        <tbody>
        @foreach($case['history'] as $one)
            <tr>
                <td class="num">{{ $one['revision'] }}</td>
                <td>{{ $ui->time($one['at']) }}</td>
                <td>{{ $one['event'] }}@if($one['action'] !== null): {{ $one['action'] }}@endif</td>
                <td>{{ $one['actor'] }}</td>
                <td>{{ $one['reason'] }} @if($one['evidence'] !== null)<span class="af-small af-muted">{{ $one['evidence'] }}</span>@endif
                    @foreach($one['inputs'] as $name => $value)<span class="af-small af-muted">{{ $name }}: {{ is_bool($value) ? $ui->t($value ? 'ui_yes' : 'ui_no') : $value }} </span>@endforeach</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</section>
