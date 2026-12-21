{{--
    Guidance for the topics of one setting: packaged texts, closed until opened, without a script, a request or a form
    field. Sources open in another tab, so unsaved choices stay. View data: $ui, $guidance (Guidance\GuidanceView::of()).
--}}
<div class="af-guidance">
    <p><strong>{{ $ui->label('aFina::guidance.guidance_title') }}.</strong> {{ $ui->label('aFina::guidance.guidance_note') }}</p>
    @foreach($guidance['notes'] as $note)<p>{{ $note }}</p>@endforeach
    @foreach($guidance['contexts'] as $context)
        <details class="af-act">
            <summary>{{ $context['name'] }}</summary>
            @foreach($context['cases'] as $case)
                <p><strong>{{ $case['topic'] }}</strong></p>
                @foreach($case['gaps'] as $gap)<p><strong>{{ $gap }}</strong></p>@endforeach
                @foreach($case['records'] as $record)@include('aFina::manager.partials.guidance-record')@endforeach
                @foreach($case['others'] as $record)
                    <details class="af-act">
                        <summary>{{ $record['name'] }}</summary>
                        @include('aFina::manager.partials.guidance-record')
                    </details>
                @endforeach
            @endforeach
        </details>
    @endforeach
    @if($guidance['elsewhere'])
        <details class="af-act">
            <summary>{{ $ui->label('aFina::guidance.guidance_elsewhere') }}</summary>
            <p>{{ $ui->label('aFina::guidance.guidance_elsewhere_text') }}</p>
        </details>
    @endif
</div>
