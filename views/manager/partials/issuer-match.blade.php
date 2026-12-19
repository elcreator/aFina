{{-- The conditions of a rule in words. View data: $ui, $rule (IssuerAdmin: valid, match, raw). --}}
@if(!$rule['valid'])
    <code>{{ $rule['raw'] }}</code>
@elseif($rule['match'] === [])
    <div>{{ $ui->t('ui_issuer_every_order') }}</div>
@else
    @foreach($rule['match'] as $field => $values)
        <div>{{ $ui->t('ui_issuer_field_' . $field) }}: {{ implode(', ', array_map(fn ($v) => $v === '*' ? $ui->t('ui_issuer_any') : ($field === 'buyer' ? $ui->t('ui_issuer_buyer_' . $v) : $v), $values)) }}</div>
    @endforeach
@endif
