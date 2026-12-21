{{-- How many decisions are in each state of professional review. Never added to the checks. View data: $ui, $counts (Advice\AdviceBoard::counts()). --}}
<p class="af-small af-muted">{{ $ui->t('ui_advice_counts') }}</p>
<p>
    @foreach($counts as $state => $n)
        <span class="af-badge {{ $state === 'due' && $n > 0 ? 'is-warn' : '' }}" data-advice-count="{{ $state }}">{{ $ui->t('ui_advice_state_' . $state) }}: {{ $n }}</span>
    @endforeach
</p>
