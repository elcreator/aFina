{{-- The decisions of one review. Needs $source (key), $item and $confirmAll. --}}
@if($item['closable_by'] === 'actions_only')<p class="af-small af-muted">{{ $ui->t('ui_review_actions_only') }}</p>@endif
@if($canManage)
    @foreach($item['actions'] as $act)
        @if(($act['allowed'] ?? true) === false)
            <p class="af-small af-muted">{{ $ui->t('ui_review_action_permission', ['action' => $ui->label($act['label']), 'permission' => $act['permission']]) }}</p>
            @continue
        @endif
        <details class="af-act"><summary>{{ $ui->label($act['label']) }}</summary>
            <form class="af-form" method="post" action="{{ $ui->action(($act['preview'] ?? false) ? 'reviews/preview' : 'reviews/act') }}">
                @include('aFina::manager.partials.form')
                <input type="hidden" name="source" value="{{ $source }}">
                <input type="hidden" name="id" value="{{ $item['id'] }}">
                <input type="hidden" name="action" value="{{ $act['key'] }}">
                @if($act['confirm'] !== '')<p class="af-small af-warn">{{ $ui->label($act['confirm']) }}</p>@endif
                @include('aFina::manager.partials.review-inputs', ['inputs' => $act['inputs'] ?? [], 'values' => []])
                @if($act['preview'] ?? false)
                    <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_review_preview') }}</button>
                @else
                    <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                    @if($confirmAll || $act['needs_confirm'])<label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_confirm_irreversible') }}</label>@endif
                    <button type="submit" class="af-btn is-plain">{{ $ui->label($act['label']) }}</button>
                @endif
            </form>
        </details>
    @endforeach
    @foreach($item['closable_by'] === 'actions_only' ? [] : ['resolve' => 'is-plain', 'dismiss' => 'is-danger'] as $action => $tone)
        <details class="af-act"><summary>{{ $ui->t('ui_review_' . $action) }}</summary>
            <form class="af-form" method="post" action="{{ $ui->action('reviews/' . $action) }}">
                @include('aFina::manager.partials.form')
                <input type="hidden" name="source" value="{{ $source }}">
                <input type="hidden" name="id" value="{{ $item['id'] }}">
                <p class="af-small">{{ $ui->t('ui_review_' . $action . '_note') }}</p>
                <label>{{ $ui->t('ui_reason') }}<input type="text" name="reason" required maxlength="500"></label>
                <label class="af-check"><input type="checkbox" name="confirm" value="1" required> {{ $ui->t('ui_confirm_irreversible') }}</label>
                <button type="submit" class="af-btn {{ $tone }}">{{ $ui->t('ui_review_' . $action) }}</button>
            </form>
        </details>
    @endforeach
@endif
