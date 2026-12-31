{{-- Payments counted from a paid status alone, one form per payment and decision. Needs $captures (EarlierCaptureAdmin::page()). --}}
@if($captures['rows'] !== [] || $captures['next'] !== null || $captures['after'] > 0 || $captures['decided'] !== [])
<section class="af-card" id="af-captures" style="margin-bottom:.75rem">
    <h3>{{ $ui->t('ui_captures') }}</h3>
    <p class="af-small">{{ $ui->t('ui_captures_intro') }}</p>
    @if(!$captures['ready'])<p class="af-note">{{ $ui->t('ui_captures_migrate') }}</p>@endif
    @if($captures['rows'] === [])
        <p class="af-small af-muted">{{ $ui->t('ui_captures_none') }}</p>
    @else
        <table class="af-table">
            <thead><tr><th>{{ $ui->t('ui_captures_payment') }}</th><th>{{ $ui->t('ui_captures_counted') }}</th><th></th></tr></thead>
            <tbody>
            @foreach($captures['rows'] as $row)
                <tr>
                    <td>
                        {{ $ui->t('ui_captures_order', ['order' => $row['order']]) }} · {{ $row['amount'] }} · {{ $row['method'] }} · {{ $row['environment'] }}
                        @if($row['held_minor'] === 0)
                            <div class="af-small">{{ $ui->t('ui_captures_refunded') }}</div>
                        @elseif($row['holds'] !== $row['amount'])
                            <div class="af-small">{{ $ui->t('ui_captures_holds', ['amount' => $row['holds']]) }}</div>
                        @endif
                        <div class="af-small af-muted">{{ $row['payment'] }} · ledger:{{ $row['ledger_row'] }}</div>
                    </td>
                    <td class="af-small">{{ $row['captured_at'] }} {{ $row['zone'] }}@if($row['zone_from'] !== 'recorded') ({{ $ui->t('ui_captures_zone_assumed') }})@endif</td>
                    <td>
                        @if($captures['allowed'] && $captures['ready'])
                            <details class="af-act"><summary>{{ $ui->t('ui_captures_confirm') }}</summary>
                                <form class="af-form" method="post" action="{{ $ui->action('reviews/capture/confirm') }}">
                                    @include('aFina::manager.partials.form')
                                    <input type="hidden" name="payment" value="{{ $row['payment'] }}">
                                    <p class="af-small">{{ $ui->t('ui_captures_confirm_note') }}</p>
                                    <label>{{ $ui->t('ui_captures_reference') }}<input type="text" name="reference" maxlength="191"></label>
                                    <label>{{ $ui->t('ui_captures_reason') }}<input type="text" name="reason" maxlength="500"></label>
                                    <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_captures_confirm_check', ['amount' => $row['amount'], 'order' => $row['order']]) }}</label>
                                    <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_captures_confirm') }}</button>
                                </form>
                            </details>
                            @if($row['held_minor'] > 0)
                                <details class="af-act"><summary>{{ $ui->t('ui_captures_reverse') }}</summary>
                                    <form class="af-form" method="post" action="{{ $ui->action('reviews/capture/reverse') }}">
                                        @include('aFina::manager.partials.form')
                                        <input type="hidden" name="payment" value="{{ $row['payment'] }}">
                                        <input type="hidden" name="order" value="{{ $row['order'] }}">
                                        <input type="hidden" name="held" value="{{ $row['held_minor'] }}">
                                        <p class="af-small">{{ $ui->t('ui_captures_reverse_note') }}</p>
                                        <p class="af-small af-warn">{{ $ui->t('ui_captures_reverse_documents') }}</p>
                                        @if(($captures['consumers'][$row['environment']] ?? []) !== [])
                                            <p class="af-small">{{ $ui->t('ui_captures_reverse_consumers', ['consumers' => implode(', ', $captures['consumers'][$row['environment']])]) }}</p>
                                        @endif
                                        <p class="af-small">{{ $ui->t('ui_captures_reverse_again') }}</p>
                                        <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                                        <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_captures_reverse_check', ['amount' => $row['holds'], 'order' => $row['order']]) }}</label>
                                        <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_captures_reverse') }}</button>
                                    </form>
                                </details>
                            @endif
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
    @if($captures['after'] > 0)<a class="af-small" href="{{ $ui->url(['captures_after' => null]) }}#af-captures">{{ $ui->t('ui_captures_first') }}</a>@endif
    @if($captures['next'] !== null)<a class="af-small" href="{{ $ui->url(['captures_after' => $captures['next']]) }}#af-captures">{{ $ui->t('ui_captures_next') }}</a>@endif
    @if($captures['decided'] !== [])
        <h4>{{ $ui->t('ui_captures_decided') }}</h4>
        @foreach($captures['decided'] as $row)
            <div class="af-small af-muted">{{ $ui->t('ui_captures_decided_' . $row['state'], ['time' => $ui->time($row['at']), 'order' => $row['order'], 'amount' => $row['amount'],
                'actor' => $row['actor'], 'reason' => $row['reason'] ?? $ui->t('ui_review_detail_hidden')]) }}</div>
        @endforeach
    @endif
</section>
@endif
