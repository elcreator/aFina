{{--
    One field of a connection form, by the provider's schema. Secrets post as credentials[key] and are never
    filled in: the input only says whether one is stored. View data: $ui, $field (with value and stored on edit),
    $creating (the add form: a field known only once the connection exists is disabled, and secrets are required too).
--}}
@php
    $name = ($field['secret'] ? 'credentials' : 'config') . '[' . $field['key'] . ']';
    $creating ??= false;
    $value = $field['value'] ?? $field['default'] ?? null;
    $bound = $field['bound_after_connect'] ?? false;
    $later = $creating && ($field['after_create'] ?? false);
    // A field bound after connect is filled in by its package later, so the form never insists on it.
    $required = $field['required'] && (!$field['secret'] || $creating) && !$bound && !$later;
    $pattern = $field['pattern'] ?? '';
    $mark = match (true) {
        $later => 'ui_after_create',
        // A checkbox always has a value, and what a package fills in after connect is neither: its help says when to enter it.
        $field['type'] === 'bool' || $bound => null,
        $field['required'] => 'ui_required',
        // Left empty it still has a value, so "optional" would hide what applies.
        is_scalar($field['default'] ?? null) && $field['default'] !== '' => 'ui_default_value',
        default => 'ui_optional',
    };
    // The help stays outside the label, which would pass a click on it to the input. A structured field brings its inner fields' help.
    $inner = $field['items']['fields'] ?? $field['fields'] ?? [];
    $guides = [];
    foreach (array_filter([$field['guide'] ?? null, $field['items']['guide'] ?? null, ...array_column($inner, 'guide')]) as $candidate) {
        $guides[$candidate['anchor'] ?? count($guides)] ??= $candidate;
    }
    $guides = array_values($guides);
@endphp
@if($guides !== [])<div>@endif
<label id="af-field-{{ $field['key'] }}">
    <span>{{ $field['label'] }}@if($mark !== null) <span class="af-small">({{ $ui->t($mark, ['value' => (string) ($field['default'] ?? '')]) }})</span>@endif</span>
    @if($later)
        <input type="text" disabled placeholder="{{ $ui->t('ui_after_create_hint') }}">
    @elseif($field['secret'])
        <input type="password" name="{{ $name }}" autocomplete="new-password" @if($required) required @endif @if($pattern !== '') pattern="{{ $pattern }}" @endif
            placeholder="{{ ($field['stored'] ?? false) ? $ui->t('ui_connection_secret_stored') : $ui->t('ui_connection_secret_missing') }}">
    @elseif($field['choices_after_connect'] ?? false)
        @if(isset($field['choices']))
            {{-- Offered by the provider once connected; the stored value stays selectable even when it is no longer listed. --}}
            @php $listed = array_column($field['choices'], 'label', 'value'); @endphp
            @if($field['choices_incomplete'] ?? false)
                {{-- Past the display limit: a text input with suggestions, checked against the full list on save. --}}
                <input type="text" name="{{ $name }}" value="{{ $value }}" list="{{ $name }}-choices" maxlength="{{ \Elcreator\aFina\Connections\ConnectionField::MAX_LENGTH }}" autocomplete="off">
                <datalist id="{{ $name }}-choices">
                    @foreach($field['choices'] as $choice)
                        <option value="{{ $choice['value'] }}">{{ $choice['label'] }}</option>
                    @endforeach
                </datalist>
                <span class="af-small">{{ $ui->t('ui_connection_choices_incomplete', ['shown' => count($field['choices']), 'total' => $field['choices_total']]) }}</span>
            @else
            <select name="{{ $name }}">
                <option value=""></option>
                @if($value !== null && $value !== '' && !isset($listed[$value]))
                    <option value="{{ $value }}" selected>{{ $value }} ({{ $ui->t('ui_connection_choice_unlisted') }})</option>
                @endif
                @foreach($field['choices'] as $choice)
                    <option value="{{ $choice['value'] }}" @if($value === $choice['value']) selected @endif>{{ $choice['label'] }} ({{ $choice['value'] }})</option>
                @endforeach
            </select>
            @endif
        @else
            {{-- No list to choose from: the stored value is posted back unchanged, so saving the form does not drop it. --}}
            @if($value !== null && $value !== '')<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endif
            <span>{{ $value === null || $value === '' ? '-' : $value }}</span>
            <span class="af-small">{{ isset($field['choices_error']) ? $ui->t('ui_connection_choices_error', ['error' => $field['choices_error']]) : $ui->t('ui_connection_choices_pending') }}</span>
        @endif
    @elseif($field['type'] === 'bool')
        <input type="hidden" name="{{ $name }}" value="0">
        <span class="af-check"><input type="checkbox" name="{{ $name }}" value="1" @if($value === true) checked @endif> {{ $ui->t('ui_yes') }}</span>
    @elseif($field['type'] === 'enum')
        <select name="{{ $name }}" @if($required) required @endif>
            {{-- On the add form a required choice starts empty, so the first option is never saved unseen. --}}
            @if(!$field['required'] || ($creating && $value === null))<option value=""></option>@endif
            @foreach($field['options'] as $option)
                <option value="{{ $option }}" @if($value === $option) selected @endif>{{ $option }}</option>
            @endforeach
        </select>
    @elseif($field['type'] === 'int')
        <input type="number" step="1" name="{{ $name }}" value="{{ $value }}" @if($required) required @endif>
    @elseif(in_array($field['type'], ['list', 'object'], true))
        {{-- Structured: edited as JSON, checked against the field's schema on save. --}}
        <textarea name="{{ $name }}" rows="4" class="af-wide" @if($required) required @endif>{{ $value === null ? '' : json_encode($field['type'] === 'object' ? (object) $value : $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</textarea>
    @elseif($field['type'] === 'text')
        <textarea name="{{ $name }}" rows="3" @if($required) required @endif>{{ $value }}</textarea>
    @else
        <input type="text" class="af-wide" name="{{ $name }}" value="{{ $value }}" maxlength="2000" @if($required) required @endif
            @if($pattern !== '') pattern="{{ $pattern }}" @if($field['help'] !== '') title="{{ $field['help'] }}" @endif @endif>
    @endif
    @if($field['help'] !== '')<span class="af-small">{{ $field['help'] }}</span>@endif
</label>
@if($guides !== [])
    @foreach($guides as $guide)
        @include('aFina::manager.partials.setting-help')
    @endforeach
</div>
@endif
