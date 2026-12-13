<?php

it('stacks a row action form: full-width fields, the button on its own line', function () {
    // Retry now, Redeliver, Ignore and the refund decisions open such a form inside a table cell.
    $styles = (string) file_get_contents(dirname(__DIR__, 2) . '/views/manager/partials/styles.blade.php');

    expect($styles)->toContain('td details.af-act > .af-form { flex-direction: column; align-items: stretch; }')
        ->and($styles)->toContain('td details.af-act > .af-form > label:not(.af-check) > :is(input, select, textarea) { width: 100%; box-sizing: border-box; }')
        ->and($styles)->toContain('td details.af-act > .af-form > .af-btn { align-self: flex-start; }');
});
