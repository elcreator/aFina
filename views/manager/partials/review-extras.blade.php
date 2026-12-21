{{-- What is decided already, what follows, until when and where to look. Needs $item. --}}
@if(isset($item['pending']))<div class="af-small"><strong>{{ $ui->t('ui_review_pending') }}</strong> {{ $item['pending'] }}</div>@endif
@if(isset($item['deadline']))<div class="af-small"><strong>{{ $ui->t('ui_review_deadline') }}</strong> {{ $item['deadline'] }}@if($item['overdue']) <span class="af-badge is-bad">{{ $ui->t('ui_deadline_state_overdue') }}</span>@endif</div>@endif
@if(isset($item['consequence']))<div class="af-small"><strong>{{ $ui->t('ui_review_consequence') }}</strong> {{ $item['consequence'] }}</div>@endif
@foreach($item['links'] ?? [] as $link)
    @if(str_starts_with($link['url'], '?'))
        <a class="af-small" href="{{ $ui->moduleUrl . $link['url'] }}">{{ $ui->label($link['label']) }}</a>
    @else
        <a class="af-small" href="{{ $link['url'] }}" target="_blank" rel="noopener noreferrer">{{ $ui->label($link['label']) }}</a>
    @endif
@endforeach
