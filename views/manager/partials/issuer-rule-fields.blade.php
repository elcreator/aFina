{{-- The service and the conditions of a rule. View data: $ui, $data, $value (text by field name). --}}
<div class="af-fields">
    <label>{{ $ui->t('ui_issuer_service') }}
        <select name="provider" required>
            <option value=""></option>
            @foreach($data['services'] as $s)
                <option value="{{ $s['provider'] }}" @selected(($value['provider'] ?? '') === $s['provider'])>{{ $ui->label($s['label']) }}</option>
            @endforeach
        </select>
    </label>
    @foreach(\Elcreator\aFina\Documents\Issuers\IssuerRules::FIELDS as $field)
        <label>{{ $ui->t('ui_issuer_field_' . $field) }}
            @if($field === 'buyer')
                <select name="buyer">
                    <option value="">{{ $ui->t('ui_issuer_unchecked') }}</option>
                    @foreach(['business' => 'ui_issuer_buyer_business', 'consumer' => 'ui_issuer_buyer_consumer', '*' => 'ui_issuer_any'] as $key => $text)
                        <option value="{{ $key }}" @selected(($value['buyer'] ?? '') === $key)>{{ $ui->t($text) }}</option>
                    @endforeach
                </select>
            @else
                <input type="text" name="{{ $field }}" maxlength="1000" autocomplete="off" value="{{ $value[$field] ?? '' }}" placeholder="{{ $ui->t('ui_issuer_unchecked') }}">
            @endif
        </label>
    @endforeach
</div>
<p class="af-small af-muted">{{ $ui->t('ui_issuer_values_note') }}</p>
