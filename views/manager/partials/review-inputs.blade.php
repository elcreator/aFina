{{-- The fields of a review action. Needs $inputs and $values (by key, as checked before; empty at first). --}}
@foreach($inputs as $in)
    @php($value = $values[$in['key']] ?? null)
    @if($in['type'] === 'bool')
        <label>{{ $ui->label($in['label']) }}
            <select name="inputs[{{ $in['key'] }}]" @required($in['required'])>
                <option value=""></option>
                <option value="1"{{ $value === true ? ' selected' : '' }}>{{ $ui->t('ui_yes') }}</option>
                <option value="0"{{ $value === false ? ' selected' : '' }}>{{ $ui->t('ui_no') }}</option>
            </select>
        </label>
    @else
        <label>{{ $ui->label($in['label']) }}
            @if($in['type'] === 'enum')
                <select name="inputs[{{ $in['key'] }}]" @required($in['required'])>
                    <option value=""></option>
                    @foreach($in['options'] as $option)<option value="{{ $option }}"{{ $value === $option ? ' selected' : '' }}>{{ $option }}</option>@endforeach
                </select>
            @elseif($in['type'] === 'country')
                <select name="inputs[{{ $in['key'] }}]" @required($in['required'])>
                    <option value=""></option>
                    @foreach(\Elcreator\aFina\Addresses\Countries::names($ui->locale()) as $code => $country)<option value="{{ $code }}"{{ $value === $code ? ' selected' : '' }}>{{ $country }}</option>@endforeach
                </select>
            @elseif($in['type'] === 'number')
                <input type="text" inputmode="decimal" name="inputs[{{ $in['key'] }}]" value="{{ $value }}" maxlength="40" @required($in['required'])>
            @else
                <input type="{{ $in['type'] === 'date' ? 'date' : 'text' }}" name="inputs[{{ $in['key'] }}]" value="{{ $value }}" maxlength="{{ $in['max_length'] }}" @required($in['required'])>
            @endif
        </label>
    @endif
    @if($in['help'] !== '')<p class="af-small af-muted">{{ $ui->label($in['help']) }}</p>@endif
@endforeach
