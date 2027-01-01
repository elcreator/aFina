@if(isset($data['preview']))
    @include('aFina::manager.partials.review-preview', ['shown' => $data['preview'], 'confirmAll' => $data['confirm_all_actions']])
@elseif(isset($data['case']))
    @include('aFina::manager.partials.review-case', ['case' => $data['case']])
@else
@php
    $list = $data['list'];
    $page = $list['page'];
@endphp
@include('aFina::manager.partials.advice-notice')
<form class="af-filters" method="get" action="{{ $ui->moduleUrl }}">
    <input type="hidden" name="tab" value="reviews">
    <label>{{ $ui->t('ui_review_source') }}
        <select name="source"><option value="">{{ $ui->t('ui_all') }}</option>
            @foreach($list['choices'] as $s)<option value="{{ $s['source'] }}" @selected(($filters['source'] ?? '') === $s['source'])>{{ $ui->label($s['label']) }}</option>@endforeach
        </select>
    </label>
    <label>{{ $ui->t('ui_review_code') }}<input type="text" name="code" value="{{ $filters['code'] ?? '' }}"></label>
    <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_filter') }}</button>
    <a href="{{ $ui->url(['tab' => 'reviews']) }}">{{ $ui->t('ui_reset') }}</a>
</form>
<p class="af-note">{{ $ui->t('ui_reviews_intro') }}</p>
@if($data['gone'] ?? false)<p class="af-note">{{ $ui->t('ui_review_gone') }}</p>@endif
@if($list['sources'] === [])
    <p class="af-muted">{{ $ui->t('ui_reviews_none') }}</p>
@endif
@foreach($list['sources'] as $s)
    <section class="af-card" style="margin-bottom:.75rem">
        <h3>{{ $ui->label($s['label']) }} <span class="af-badge {{ $s['open'] > 0 ? 'is-warn' : 'is-ok' }}">{{ $ui->t('ui_review_open', ['n' => $s['open']]) }}</span></h3>
        @if($s['failed'])
            <p class="af-small af-muted">{{ $ui->t('ui_review_failed') }}</p>
        @elseif($s['items'] === [])
            <p class="af-small af-muted">{{ $ui->t('ui_review_empty') }}</p>
        @else
            <table class="af-table">
                <thead><tr><th>{{ $ui->t('ui_review_code') }}</th><th>{{ $ui->t('ui_review_case') }}</th><th>{{ $ui->t('ui_review_created') }}</th><th></th></tr></thead>
                <tbody>
                @foreach($s['items'] as $item)
                    <tr>
                        <td><code>{{ $item['code'] }}</code></td>
                        <td>
                            <div>{{ $item['title'] }} <span class="af-small af-muted">{{ $item['subject'] }}</span></div>
                            @if($item['remedy'] !== '')<div class="af-small">{{ $item['remedy'] }}</div>@endif
                            @foreach($item['details'] as $name => $value)<span class="af-small af-muted">{{ $name }}: {{ $value }} </span>@endforeach
                            @isset($item['details_total'])<span class="af-small af-muted">{{ $ui->t('ui_review_details_more', ['n' => $item['details_total'] - count($item['details'])]) }}</span>@endisset
                            @include('aFina::manager.partials.review-extras')
                            @if($item['has_case'] ?? false)<div><a class="af-small" href="{{ $ui->url(['case' => $item['id'], 'source' => $s['source']]) }}">{{ $ui->t(isset($item['details_total']) ? 'ui_review_open_case' : 'ui_review_compare') }}</a></div>@endif
                        </td>
                        <td>{{ $ui->time($item['created_at']) }}</td>
                        <td>
                            @include('aFina::manager.partials.review-actions', ['source' => $s['source'], 'item' => $item, 'confirmAll' => $list['confirm_all_actions']])
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </section>
@endforeach
@includeWhen(($data['captures'] ?? null) !== null, 'aFina::manager.partials.earlier-captures', ['captures' => $data['captures'] ?? null])
@includeWhen(($data['ledgers']['rows'] ?? []) !== [] || ($data['ledgers']['page'] ?? 1) > 1, 'aFina::manager.partials.period-ledgers', ['ledgers' => $data['ledgers'] ?? null])
@php($more = collect($list['sources'])->contains(fn ($s) => $s['has_more']))
@include('aFina::manager.partials.pager', ['page' => $page, 'more' => $more])
@endif
