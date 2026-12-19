{{-- The summary of the advice notice and its full text (no script, keyboard-operable). View data: $ui. Reading changes nothing. --}}
@php($advice = $ui->advice())
<div class="af-note" id="{{ $advice->anchor() }}" data-advice-version="{{ $advice->version() }}">
    {{ $advice->summary() }}
    <details>
        <summary>{{ $ui->t('advice_notice_full_link') }}</summary>
        <h3>{{ $advice->title() }}</h3>
        @foreach($advice->paragraphs() as $paragraph)<p>{{ $paragraph }}</p>@endforeach
    </details>
</div>
