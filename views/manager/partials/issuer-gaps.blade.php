{{-- Buyers no rule matches. View data: $ui, $gaps (IssuerRuleCheck::gaps()). --}}
@foreach($gaps as $gap)
    @php
        $countries = $gap['any'] ? [$ui->t('ui_issuer_gap_any')] : [...$gap['countries'], ...($gap['others'] ? [$ui->t('ui_issuer_gap_others')] : [])];
        $example = [];
        foreach ($gap['example'] as $field => $values) {
            $example[] = $ui->t('ui_issuer_field_' . $field) . ': ' . ($values === [] ? $ui->t('ui_issuer_gap_other_value')
                : implode(', ', array_map(fn ($v) => $field === 'buyer' ? $ui->t('ui_issuer_buyer_' . $v) : $v, $values)));
        }
    @endphp
    <p>{{ $ui->t('ui_issuer_gap_' . ($gap['delivery_only'] ? 'delivery_' : '') . ($gap['partly'] ? 'partly' : 'all'), ['countries' => implode(', ', $countries), 'example' => implode('; ', $example)]) }}</p>
@endforeach
