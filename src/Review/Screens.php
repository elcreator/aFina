<?php

namespace Elcreator\aFina\Review;

/** The tabs of the aFina module and the filters an address of each may have: what a package can link to. ModuleController shows them. */
final class Screens
{
    public const TABS = ['overview', 'setup', 'connections', 'deliveries', 'mappings', 'payments', 'documents', 'issuers', 'email', 'settings', 'obligations', 'reviews', 'consumers', 'scommerce'];

    /** Query parameters each tab keeps in its links and after a change. */
    public const FILTERS = [
        'overview' => [],
        'setup' => ['environment', 'connection', 'status', 'request'],
        'connections' => ['add', 'edit'],
        'deliveries' => ['consumer', 'status', 'code', 'order', 'page', 'delivery'],
        'mappings' => ['connection'],
        'payments' => ['order', 'status', 'page', 'request_status', 'request_page'],
        'documents' => ['order', 'number', 'deadline', 'changed', 'page'],
        'issuers' => ['environment', 'edit', 'order'],
        'email' => ['purpose', 'language', 'log_environment', 'log_purpose', 'log_status', 'log_order', 'log_document', 'page',
            'mails_package', 'mails_order', 'mails_page'],
        'obligations' => ['source', 'state', 'entity', 'connection', 'environment', 'order', 'period', 'code', 'page'],
        'settings' => ['before', 'change'],
        'reviews' => ['source', 'code', 'page', 'case', 'details_page', 'captures_after', 'ledgers_page'],
        'consumers' => [],
        'scommerce' => ['from', 'to', 'status', 'ids', 'preview'],
    ];

    /** A longer value of a filter is cut, in characters. */
    public const MAX_FILTER = 191;
}
