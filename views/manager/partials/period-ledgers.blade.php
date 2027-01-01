{{-- The ledgers postings were planned or reported for, with the standing answer of a person. Needs $ledgers, a page of LedgerAdmin::list(). --}}
@php
    $name = fn (array $row) => $ui->t('ui_ledger_name', ['ledger' => trim("{$row['ledger']->provider} {$row['ledger']->entity} {$row['ledger']->ledger}"),
        'environment' => $row['ledger']->environment, 'connection' => $row['ledger']->connectionId === '' ? '-' : $row['ledger']->connectionId]);
@endphp
<section class="af-card" id="af-ledgers" style="margin-bottom:.75rem">
    <h3>{{ $ui->t('ui_ledgers') }}</h3>
    <p class="af-small">{{ $ui->t('ui_ledgers_intro') }}</p>
    <table class="af-table">
        <thead><tr><th>{{ $ui->t('ui_ledger') }}</th><th>{{ $ui->t('ui_ledger_reported') }}</th><th>{{ $ui->t('ui_ledger_answer') }}</th><th></th></tr></thead>
        <tbody>
        @foreach($ledgers['rows'] as $row)
            <tr>
                <td>{{ $name($row) }}@if($row['waiting'] > 0)<div class="af-small af-muted">{{ $ui->t('ui_ledger_waiting', ['n' => $row['waiting']]) }}</div>@endif</td>
                <td class="af-small">{{ $row['reported'] === null ? $ui->t('ui_ledger_not_reported') : $ui->time($row['reported']['at']) . ' · ' . $row['reported']['source'] }}</td>
                <td>
                    @if($row['standing'] === null)
                        <span class="af-badge">{{ $ui->t('ui_ledger_asks') }}</span>
                    @else
                        <span class="af-badge is-warn">{{ $ui->t('ui_ledger_open') }}</span>
                    @endif
                    @foreach($row['history'] as $act)
                        <div class="af-small af-muted">{{ $ui->t('ui_ledger_' . $act['event'], ['time' => $ui->time($act['at']), 'actor' => $act['actor'],
                            'reason' => $act['reason'] ?? $ui->t('ui_review_detail_hidden')]) }}</div>
                    @endforeach
                </td>
                <td>
                    @if($canManage && $row['standing'] === null)
                        <details class="af-act"><summary>{{ $ui->t('ui_ledger_give') }}</summary>
                            <form class="af-form" method="post" action="{{ $ui->action('reviews/ledger/open') }}">
                                @include('aFina::manager.partials.form')
                                <input type="hidden" name="ledger" value="{{ $row['id'] }}">
                                <input type="hidden" name="seen" value="{{ $row['seen'] }}">
                                <p class="af-small af-warn">{{ $ui->t('ui_ledger_give_note') }}</p>
                                <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                                <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_ledger_give_confirm', ['ledger' => $name($row)]) }}</label>
                                <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_ledger_give') }}</button>
                            </form>
                        </details>
                    @elseif($canManage)
                        <details class="af-act"><summary>{{ $ui->t('ui_ledger_withdraw') }}</summary>
                            <form class="af-form" method="post" action="{{ $ui->action('reviews/ledger/withdraw') }}">
                                @include('aFina::manager.partials.form')
                                <input type="hidden" name="answer" value="{{ $row['standing']['id'] }}">
                                <p class="af-small">{{ $ui->t('ui_ledger_withdraw_note') }}</p>
                                <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                                <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_ledger_withdraw_confirm', ['ledger' => $name($row)]) }}</label>
                                <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_ledger_withdraw') }}</button>
                            </form>
                        </details>
                        @if($row['waiting'] > 0)
                            <form method="post" action="{{ $ui->action('reviews/ledger/recheck') }}">
                                @include('aFina::manager.partials.form')
                                <input type="hidden" name="ledger" value="{{ $row['id'] }}">
                                <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_ledger_recheck') }}</button>
                            </form>
                        @endif
                    @endif
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>
    @include('aFina::manager.partials.pager', ['param' => 'ledgers_page', 'page' => $ledgers['page'], 'more' => $ledgers['has_more']])
</section>
