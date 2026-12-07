<!DOCTYPE html>
<html lang="{{ $ui->locale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ $ui->t('module_name') }}</title>
    @include('aFina::manager.partials.styles')
</head>
<body>
<div class="af-shell">
    <div class="af-alert af-error" role="alert">{{ $ui->t('ui_denied') }}</div>
</div>
</body>
</html>
