<?php

namespace Elcreator\aFina\Connections;

use Elcreator\aFina\Documents\LegalDocument;

/**
 * A {@see ConnectionSource} that knows where its connections and their documents are in the service's own web app.
 * Optional. The manager module shows the links next to the connection and the document; opening one needs a login
 * there, so a link carries no token and grants nothing.
 *
 * Both are computed from what is stored: never call the service here. Only `https://` addresses are shown.
 */
interface LinkingConnectionSource extends ConnectionSource
{
    /** @return list<array{label: string, url: string}> the label is text or a translation key (`package::file.key`) */
    public function connectionLinks(Connection $connection): array;

    /**
     * Links of a document recorded under this connection, such as the invoice and its customer.
     *
     * @return list<array{label: string, url: string}>
     */
    public function documentLinks(Connection $connection, LegalDocument $document): array;
}
