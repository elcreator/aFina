{{-- What an action would do, and the form that runs exactly that. Needs $shown (Operations::reviewPreview()) and $confirmAll. --}}
@php
    $item = $shown['item'];
    $act = array_column($item['actions'], null, 'key')[$shown['action']];
@endphp
@include('aFina::manager.partials.advice-notice')
<p><a href="{{ $ui->url() }}">{{ $ui->t('ui_review_back') }}</a></p>
<section class="af-card">
    <h3>{{ $item['title'] }} <span class="af-small af-muted">{{ $item['subject'] }}</span></h3>
    <h4>{{ $ui->label($act['label']) }}</h4>
    <p class="af-small af-muted">{{ $ui->t('ui_review_preview_note') }}</p>
    @if($shown['preview']['text'] !== '')<p>{{ $ui->label($shown['preview']['text']) }}</p>@endif
    @isset($shown['preview']['table'])
        @include('aFina::manager.partials.review-table', ['table' => $shown['preview']['table']])
    @endisset
    <form class="af-form" method="post" action="{{ $ui->action('reviews/act') }}">
        @include('aFina::manager.partials.form')
        <input type="hidden" name="source" value="{{ $shown['source'] }}">
        <input type="hidden" name="id" value="{{ $item['id'] }}">
        <input type="hidden" name="action" value="{{ $act['key'] }}">
        <input type="hidden" name="preview_token" value="{{ $shown['preview_token'] }}">
        @if($act['confirm'] !== '')<p class="af-small af-warn">{{ $ui->label($act['confirm']) }}</p>@endif
        @include('aFina::manager.partials.review-inputs', ['inputs' => $act['inputs'] ?? [], 'values' => $shown['inputs']])
        @if(isset($act['inputs']))<button type="submit" class="af-btn is-plain" formaction="{{ $ui->action('reviews/preview') }}" formnovalidate>{{ $ui->t('ui_review_preview_again') }}</button>@endif
        <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" value="{{ $old['reason'] ?? '' }}" required maxlength="500"></label>
        @if($confirmAll || $act['needs_confirm'])<label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_confirm_irreversible') }}</label>@endif
        <button type="submit" class="af-btn">{{ $ui->label($act['label']) }}</button>
    </form>
</section>
