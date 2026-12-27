{{-- The service and the conditions of a rule. View data: $ui, $data, $value (text by field name). --}}
@php
    $countries = [];
    foreach (\Elcreator\aFina\Addresses\Countries::names($ui->locale()) as $code => $country) {
        $countries[$code] = "{$country} ({$code})";
    }
    $lists = ['country' => $countries, 'billing_country' => $countries, 'delivery_country' => $countries,
        'currency' => \Elcreator\aFina\Events\CurrencyTable::names($ui->locale()), 'domain' => \Elcreator\aFina\SCommerce\Sites::names()];
@endphp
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
        @if($field === 'buyer')
            <label>{{ $ui->t('ui_issuer_field_buyer') }}
                <select name="buyer">
                    <option value="">{{ $ui->t('ui_issuer_unchecked') }}</option>
                    @foreach(['business' => 'ui_issuer_buyer_business', 'consumer' => 'ui_issuer_buyer_consumer', '*' => 'ui_issuer_any'] as $key => $text)
                        <option value="{{ $key }}" @selected(($value['buyer'] ?? '') === $key)>{{ $ui->t($text) }}</option>
                    @endforeach
                </select>
            </label>
        @else
            @include('aFina::manager.partials.value-list', ['name' => $field, 'label' => $ui->t('ui_issuer_field_' . $field), 'value' => $value[$field] ?? '', 'options' => $lists[$field],
                'other' => $field === 'domain' ? $ui->t('ui_issuer_other_domain') : null])
        @endif
    @endforeach
</div>
<p class="af-small af-muted">{{ $ui->t('ui_issuer_values_note') }}</p>
