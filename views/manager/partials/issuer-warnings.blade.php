{{--
    What a correct change of the rules leaves out. View data: $ui, $warnings (IssuerAdmin warnings), $accept (show the
    checkbox that confirms them).
--}}
<strong>{{ $ui->t('ui_issuer_warn_title') }}</strong>
@if($warnings['empty'])
    <p>{{ $ui->t('ui_issuer_warn_empty') }}</p>
@elseif(!$warnings['gaps_checked'])
    <p>{{ $ui->t('ui_issuer_warn_gaps_unchecked') }}</p>
@else
    @include('aFina::manager.partials.issuer-gaps', ['gaps' => $warnings['gaps']])
@endif
@foreach($warnings['waits'] as $field)
    <p>{{ $ui->t('ui_issuer_warn_waits', ['field' => $ui->t('ui_issuer_field_' . $field)]) }}</p>
@endforeach
@foreach($warnings['unreached'] as $n)
    <p>{{ $ui->t('ui_issuer_warn_unreached', ['n' => $n]) }}</p>
@endforeach
@if($warnings['address'])
    <p>{{ $ui->t('ui_issuer_warn_address') }}</p>
@endif
@if($warnings['unchecked'] !== [])
    <p>{{ $ui->t('ui_issuer_warn_rules_unchecked', ['n' => implode(', ', $warnings['unchecked'])]) }}</p>
@endif
@foreach($warnings['plans'] ?? [] as $plan)
    <p>{{ $ui->t('ui_issuer_warn_plan', ['id' => $plan['id'], 'date' => $plan['date'], 'zone' => $plan['zone']]) }}</p>
@endforeach
@if($accept)
    <label class="af-check"><input type="checkbox" name="accept_warnings" value="1" required> {{ $ui->t('ui_issuer_warn_accept') }}</label>
@endif
