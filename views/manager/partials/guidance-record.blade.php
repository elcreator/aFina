{{-- One version of a guidance record. View data: $ui, $record (from Guidance\GuidanceView::of()). --}}
<div data-guidance="{{ $record['ref'] }}" @if($record['english']) lang="en" @endif>
    @if($record['english'])<p><em>{{ $ui->label('aFina::guidance.english_only') }}</em></p>@endif
    <p>{{ $record['title'] }}. {{ $record['period'] }}@if($record['review'] !== '') <strong>{{ $record['review'] }}</strong>@endif</p>
    @foreach($record['warnings'] as $warning)<p><strong>{{ $warning }}</strong></p>@endforeach
    @if($record['stale'])<p>{{ $ui->label('aFina::guidance.stale_note') }}</p>@endif
    <ul>
        @foreach($record['statements'] as $statement)
            <li><strong>{{ $statement['label'] }}:</strong> {{ $statement['text'] }}
                @if($statement['source'] !== null)
                    <div class="af-small af-muted">{{ $ui->label('aFina::guidance.source') }}
                        @if($statement['source']['url'] !== '')<a href="{{ $statement['source']['url'] }}" target="_blank" rel="noopener noreferrer" @if($statement['source']['language'] !== '') hreflang="{{ $statement['source']['language'] }}" @endif>{{ $statement['source']['name'] }}</a>@else{{ $statement['source']['name'] }}@endif, {{ $statement['source']['authority'] }}, {{ $statement['source']['state'] }}
                    </div>
                @endif
            </li>
        @endforeach
    </ul>
    <p>{{ $ui->label('aFina::guidance.limits') }}</p>
    <ul>@foreach($record['limits'] as $limit)<li>{{ $limit }}</li>@endforeach</ul>
    <p><strong>{{ $ui->label('aFina::guidance.ask') }}</strong> {{ $record['question'] }}</p>
    <p class="af-small af-muted">{{ $record['sources'] }} <code>{{ $record['ref'] }}</code></p>
</div>
