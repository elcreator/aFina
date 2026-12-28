<?php

namespace Elcreator\aFina\Connections;

use Elcreator\aFina\Support\EventTime;
use Illuminate\Support\Facades\DB;

/**
 * The time zone a service works in, as a setting of its connection: for services that tell a bare day or a time without an
 * offset. It is neither the website's time zone nor that of the books, and nothing stands in for it while it is not set.
 * A package adds the field in the form its declaration takes; the setup check `time_zone` then says when it is not set.
 */
final class ProviderZone
{
    /** The connection setting, an IANA name. */
    public const FIELD = 'time_zone';

    /** Tells this field from one a package declares itself under the same key, with a check of its own. */
    public const LABEL = 'aFina::global.connection_field_time_zone';
    public const HELP = 'aFina::global.connection_field_time_zone_help';

    /**
     * The field for a ConnectionSource.
     *
     * @param string $help translation key (any namespace) or plain text, such as where the service shows its time zone
     */
    public static function field(string $help = self::HELP): ConnectionField
    {
        return new ConnectionField(self::FIELD, 'enum', options: \DateTimeZone::listIdentifiers(), label: self::LABEL, help: $help);
    }

    /**
     * The field for `ConnectorManifest::$publicSettings`.
     *
     * @return array<string, mixed>
     */
    public static function connectorSetting(string $help = self::HELP): array
    {
        return ['key' => self::FIELD, 'type' => 'select', 'label' => self::LABEL, 'required' => false, 'options' => \DateTimeZone::listIdentifiers(), 'help' => $help];
    }

    /**
     * The field for `ProviderManifest::$configSchema`.
     *
     * @return array<string, mixed>
     */
    public static function providerSetting(string $help = self::HELP): array
    {
        return ['type' => 'enum'] + self::connectorSetting($help);
    }

    /** Whether connections of this kind have the field as declared here. */
    public static function declaredBy(?ConnectionSchema $schema): bool
    {
        return $schema?->field(self::FIELD)?->label === self::LABEL;
    }

    /**
     * The time zone a connection names; null when it names none.
     *
     * @param array<string, mixed> $config Connection::config()
     */
    public static function of(array $config): ?string
    {
        $zone = $config[self::FIELD] ?? null;
        $zone = is_string($zone) ? trim($zone) : '';

        return EventTime::isZone($zone) ? $zone : null;
    }

    /**
     * The time zones of those connections that name one, by connection id. Ids that belong to no connection are left out.
     *
     * @param list<string> $ids
     * @return array<string, string>
     */
    public static function ofConnections(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (string $id) => $id !== '')));

        if ($ids === [] || !ConnectionRepository::installed()) {
            return [];
        }

        $configs = DB::table('afina_connections')->whereIn('id', $ids)->pluck('config', 'id')->all();

        return array_filter(array_map(static function (mixed $config): ?string {
            $config = is_string($config) ? json_decode($config, true) : null;

            return is_array($config) ? self::of($config) : null;
        }, $configs), is_string(...));
    }
}
