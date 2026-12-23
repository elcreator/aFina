{{--
    One question exactly as the accountant sees it, for the preview and the page to print. View data: $ui, $question (a question of
    Questionnaires::preview() or export(); `current` is left out for those who only view aFina).
--}}
@php($help = $question['help'] + ['question' => '', 'why' => '', 'advice' => '', 'consequences' => '', 'later' => '', 'examples' => []])
<h4>{{ $ui->label($question['topic'], $question['params']) }}</h4>
<p class="af-small af-muted">{{ $question['label'] === '' ? '' : $question['label'] . ' · ' }}<code>{{ $question['subject'] }}</code> · {{ $ui->t('ui_advice_ask', ['who' => $ui->t('ui_setup_who_' . $question['role'])]) }}</p>
@if($help['question'] !== '')<p><strong>{{ $help['question'] }}</strong></p>@endif
@if($help['why'] !== '')<p>{{ $help['why'] }}</p>@endif
@if(str_starts_with($question['subject'], 'connection:') && array_key_exists('current', $question))
    <p>{{ $ui->t('ui_questions_current') }}: @if($question['current'] === null || $question['current'] === ''){{ $ui->t('ui_questions_current_none') }}@else<code>{{ $ui->json($question['current']) }}</code>@endif</p>
@endif
@if($question['choices'] !== [])
    <ul>@foreach($question['choices'] as $value => $text)<li>@if(!in_array((string) $value, ['0', '1'], true))<strong>{{ $value }}</strong>: @endif{{ $text }}</li>@endforeach</ul>
@endif
@foreach($help['examples'] as $example)
    <p><em>{{ $example['title'] }}</em></p>
    <ul>@foreach($example['lines'] as $line)<li>{{ $line }}</li>@endforeach</ul>
@endforeach
@foreach(['consequences', 'advice', 'later'] as $part)
    @if($help[$part] !== '')<p><strong>{{ $ui->label('aFina::guidance.' . $part) }}</strong> {{ $help[$part] }}</p>@endif
@endforeach
