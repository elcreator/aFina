{{-- The places of a setting that differ, hidden values masked. View data: $ui, $diff (list of path, change, old, new). --}}
@if($diff === [])
    <p class="af-small af-muted">{{ $ui->t('ui_set_no_difference') }}</p>
@else
    <div class="af-wrap"><table class="af-table">
        <thead><tr><th>{{ $ui->t('ui_set_diff_path') }}</th><th>{{ $ui->t('ui_set_old') }}</th><th>{{ $ui->t('ui_set_new') }}</th></tr></thead>
        <tbody>
        @foreach($diff as $place)
            <tr>
                <td><code>{{ $place['path'] === '' ? '/' : $place['path'] }}</code><div class="af-small af-muted">{{ $ui->t('ui_set_change_' . $place['change']) }}</div></td>
                <td>@if($place['old'] !== null)<code>{{ $ui->json($place['old']) }}</code>@endif</td>
                <td>@if($place['new'] !== null)<code>{{ $ui->json($place['new']) }}</code>@endif</td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
@endif
