{{--
    A shared request to print or send: the questions as the accountant sees them and nothing else of aFina, so no tabs, names
    or connection. View data: $ui (Ui), $request (Questionnaires::export()).
--}}
<!DOCTYPE html>
<html lang="{{ $ui->locale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $ui->t('ui_questions_print_title') }}</title>
    @include('aFina::manager.partials.styles')
    <style>@media print { body { background: #fff; } .af-shell { padding: 0; } .af-panel { break-inside: avoid; } }</style>
</head>
<body>
<div class="af-shell">
    <h1>{{ $ui->t('ui_questions_print_title') }}</h1>
    <p>{{ $ui->t('ui_questions_print_ref', ['id' => $request['id'], 'revision' => $request['revision'], 'time' => $ui->time($request['expires_at'])]) }}</p>
    @if($request['effective'] !== null)<p>{{ $ui->t('ui_questions_effective', ['date' => $request['effective']['date'], 'zone' => $request['effective']['time_zone']]) }}</p>@endif
    @foreach($request['questions'] as $question)
        <section class="af-panel">@include('aFina::manager.partials.question', ['question' => $question])</section>
    @endforeach
</div>
</body>
</html>
