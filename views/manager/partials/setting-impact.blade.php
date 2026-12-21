{{-- What a change means for each group of work; not knowing is shown as such. View data: $ui, $impact (list). --}}
@if($impact !== [])
    <table class="af-table">
        <thead><tr><th>{{ $ui->t('ui_set_area') }}</th><th>{{ $ui->t('ui_set_effect') }}</th><th>{{ $ui->t('ui_set_count') }}</th><th></th></tr></thead>
        <tbody>
        @foreach($impact as $i)
            <tr>
                <td>{{ $ui->t('ui_set_area_' . $i['area']) }}@if($i['workflow'] !== '')<div class="af-small af-muted"><code>{{ $i['workflow'] }}</code></div>@endif</td>
                <td><span class="af-badge {{ $i['effect'] === 'unknown' || $i['effect'] === 'needs_review' ? 'is-warn' : '' }}">{{ $ui->t('ui_set_effect_' . $i['effect']) }}</span></td>
                <td class="num">{{ $i['count'] ?? '' }}</td>
                <td class="af-small">{{ $ui->label($i['message']) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
@endif
