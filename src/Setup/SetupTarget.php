<?php

namespace Elcreator\aFina\Setup;

use Elcreator\aFina\Guidance\SettingId;

/** Where a finding is settled: a tab of the aFina module, one setting, or a page outside the site. */
final readonly class SetupTarget
{
    public const TAB = 'tab';
    public const SETTING = 'setting';
    public const URL = 'url';

    /** @param array<string, string> $query of a tab */
    private function __construct(public string $kind, public string $value, public array $query = [], public string $connectionId = '')
    {
    }

    /**
     * @param string $tab of aFina or a package tab
     * @param array<string, string> $query the filters of the tab
     */
    public static function tab(string $tab, array $query = []): self
    {
        if (preg_match('/^[a-z][a-z0-9_]{1,31}$/D', $tab) !== 1) {
            throw new SetupException('A setup target names a tab of the aFina module.');
        }

        return new self(self::TAB, $tab, array_map('strval', $query));
    }

    /** @param string $connectionId the connection whose setting it is; '' for a setting of no connection */
    public static function setting(SettingId|string $id, string $connectionId = ''): self
    {
        return new self(self::SETTING, (string) (is_string($id) ? SettingId::parse($id) : $id), [], $connectionId);
    }

    public static function url(string $url): self
    {
        if (preg_match('~^https://[^\s<>"]{1,1900}$~Di', $url) !== 1) {
            throw new SetupException('A setup target outside the site is an https address.');
        }

        return new self(self::URL, $url);
    }

    /** @return array{kind: string, value: string, query: array<string, string>, connection_id: string} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'value' => $this->value, 'query' => $this->query, 'connection_id' => $this->connectionId];
    }

    /** @param array<string, mixed> $a */
    public static function fromArray(array $a): self
    {
        return match ($a['kind'] ?? null) {
            self::TAB => self::tab((string) $a['value'], (array) ($a['query'] ?? [])),
            self::SETTING => self::setting((string) $a['value'], (string) ($a['connection_id'] ?? '')),
            self::URL => self::url((string) $a['value']),
            default => throw new SetupException('Unknown kind of setup target.'),
        };
    }
}
