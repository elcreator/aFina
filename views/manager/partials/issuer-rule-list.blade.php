{{--
    A list of rules as IssuerAdmin shows them (listView), numbered. View data: $ui, $rules, $name (label of a provider).
--}}
@if($rules === [])
    {{ $ui->t('ui_issuer_rules_none') }}
@else
    <ol>
        @foreach($rules as $rule)
            <li>
                @include('aFina::manager.partials.issuer-match', ['rule' => $rule])
                @if($rule['provider'] !== null)<strong>{{ $name($rule['provider']) }}</strong>@endif
            </li>
        @endforeach
    </ol>
@endif
