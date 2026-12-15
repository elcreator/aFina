{{-- Links into a service's own web app (LinkingConnectionSource); aFina checked the addresses. --}}
@foreach($links as $link)
    <a href="{{ $link['url'] }}" target="_blank" rel="noopener noreferrer">{{ $ui->label($link['label']) }}<span aria-hidden="true"> ↗</span></a>@if(!$loop->last) · @endif
@endforeach
