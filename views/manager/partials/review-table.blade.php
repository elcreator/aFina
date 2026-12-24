{{-- Plain rows of a review or a preview. Needs $table. --}}
@isset($table['title'])<h4>{{ $ui->label($table['title']) }}</h4>@endisset
<div class="af-wrap">
    <table class="af-table">
        <thead><tr>@foreach($table['columns'] as $column)<th>{{ $ui->label($column) }}</th>@endforeach</tr></thead>
        <tbody>
        @foreach($table['rows'] as $row)
            <tr>@foreach($row as $cell)<td>{{ $cell ?? '-' }}</td>@endforeach</tr>
        @endforeach
        </tbody>
    </table>
</div>
@isset($table['more_rows'])<p class="af-small af-muted">{{ $ui->t('ui_review_table_more', ['n' => $table['more_rows']]) }}</p>@endisset
