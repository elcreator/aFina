{{-- Why new orders get no invoice. View data: $ui, $problems (unset or invalid, by environment), $link (whether to link to the rules). --}}
@foreach($problems as $environment => $problem)
    <div class="af-alert {{ $problem === 'invalid' ? 'af-error' : 'af-warn' }}" role="alert">
        <strong>{{ $ui->t('ui_issuer_env_' . $environment) }}.</strong> {{ $ui->t('ui_issuer_problem_' . $problem) }}
        @if($link)<a href="{{ $ui->url(['tab' => 'issuers', 'environment' => $environment]) }}">{{ $ui->t('ui_issuer_problem_link') }}</a>@endif
    </div>
@endforeach
