{{--
    The help of one setting: closed until opened, by click, touch or keyboard, without a script, a request or a form
    field, so reading it leaves unsaved choices alone. Keep it outside a <label>: a click there would reach the input.
    View data: $ui, $guide (Guidance\SettingHelps::view()).
--}}
<details class="af-act af-help" id="{{ $guide['anchor'] }}" data-setting="{{ $guide['id'] }}">
    <summary>{{ $guide['question'] }}</summary>
    @if($guide['why'] !== '')<p><strong>{{ $ui->label('aFina::guidance.why') }}.</strong> {{ $guide['why'] }}</p>@endif
    @if($guide['choices'] !== [])
        <p><strong>{{ $ui->label('aFina::guidance.choices') }}</strong></p>
        <ul>@foreach($guide['choices'] as $choice)<li><strong>{{ $choice['value'] }}</strong>: {{ $choice['text'] }}</li>@endforeach</ul>
    @endif
    @foreach($guide['examples'] as $example)
        <p><em>{{ $example['title'] }}</em></p>
        <ul>@foreach($example['lines'] as $line)<li>{{ $line }}</li>@endforeach</ul>
    @endforeach
    @includeWhen(($guide['guidance'] ?? null) !== null, 'aFina::manager.partials.guidance', ['guidance' => $guide['guidance'] ?? null])
    @foreach(['consequences', 'advice', 'later'] as $part)
        @if($guide[$part] !== '')<p><strong>{{ $ui->label('aFina::guidance.' . $part) }}</strong> {{ $guide[$part] }}</p>@endif
    @endforeach
    @if($guide['related'] !== [])<p>{{ $ui->label('aFina::guidance.related') }} {{ implode(', ', $guide['related']) }}</p>@endif
    <p><a href="#{{ $ui->advice()->anchor() }}">{{ $ui->label('aFina::guidance.notice_link') }}</a></p>
</details>
