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
                        </td>
                        <td>{{ $ui->time($item['created_at']) }}</td>
                        <td>
                            @if($item['closable_by'] === 'actions_only')<p class="af-small af-muted">{{ $ui->t('ui_review_actions_only') }}</p>@endif
                            @if($canManage)
                                @foreach($item['actions'] as $act)
                                    <details class="af-act"><summary>{{ $ui->label($act['label']) }}</summary>
                                        <form class="af-form" method="post" action="{{ $ui->action('reviews/act') }}">
                                            @include('aFina::manager.partials.form')
                                            <input type="hidden" name="source" value="{{ $s['source'] }}">
                                            <input type="hidden" name="id" value="{{ $item['id'] }}">
                                            <input type="hidden" name="action" value="{{ $act['key'] }}">
                                            @if($act['confirm'] !== '')<p class="af-small af-warn">{{ $ui->label($act['confirm']) }}</p>@endif
                                            @foreach($act['inputs'] ?? [] as $in)
                                                @if($in['type'] === 'bool')
                                                    <label>{{ $ui->label($in['label']) }}
                                                        <select name="inputs[{{ $in['key'] }}]" @required($in['required'])>
                                                            <option value=""></option>
                                                            <option value="1">{{ $ui->t('ui_yes') }}</option>
                                                            <option value="0">{{ $ui->t('ui_no') }}</option>
                                                        </select>
                                                    </label>
                                                @else
                                                    <label>{{ $ui->label($in['label']) }}
                                                        @if($in['type'] === 'enum')
                                                            <select name="inputs[{{ $in['key'] }}]" @required($in['required'])>
                                                                <option value=""></option>
                                                                @foreach($in['options'] as $option)<option value="{{ $option }}">{{ $option }}</option>@endforeach
                                                            </select>
                                                        @else
                                                            <input type="{{ $in['type'] === 'date' ? 'date' : 'text' }}" name="inputs[{{ $in['key'] }}]" maxlength="{{ $in['max_length'] }}" @required($in['required'])>
                                                        @endif
                                                    </label>
                                                @endif
                                                @if($in['help'] !== '')<p class="af-small af-muted">{{ $ui->label($in['help']) }}</p>@endif
                                            @endforeach
                                            <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                                            @if($list['confirm_all_actions'] || $act['needs_confirm'])<label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_confirm_irreversible') }}</label>@endif
                                            <button type="submit" class="af-btn is-plain">{{ $ui->label($act['label']) }}</button>
                                        </form>
                                    </details>
                                @endforeach
                                @foreach($item['closable_by'] === 'actions_only' ? [] : ['resolve' => 'is-plain', 'dismiss' => 'is-danger'] as $action => $tone)
                                    <details class="af-act"><summary>{{ $ui->t('ui_review_' . $action) }}</summary>
                                        <form class="af-form" method="post" action="{{ $ui->action('reviews/' . $action) }}">
                                            @include('aFina::manager.partials.form')
                                            <input type="hidden" name="source" value="{{ $s['source'] }}">
                                            <input type="hidden" name="id" value="{{ $item['id'] }}">
                                            <p class="af-small">{{ $ui->t('ui_review_' . $action . '_note') }}</p>
                                            <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                                            <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_confirm_irreversible') }}</label>
                                            <button type="submit" class="af-btn {{ $tone }}">{{ $ui->t('ui_review_' . $action) }}</button>
                                        </form>
                                    </details>
                                @endforeach
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </section>
@endforeach
@php($more = collect($list['sources'])->contains(fn ($s) => $s['has_more']))
@include('aFina::manager.partials.pager', ['page' => $page, 'more' => $more])
