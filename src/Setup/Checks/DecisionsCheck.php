<?php

namespace Elcreator\aFina\Setup\Checks;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Guidance\GuidanceException;
use Elcreator\aFina\Guidance\SettingId;
use Elcreator\aFina\Setup\OpenQuestion;
use Elcreator\aFina\Setup\SetupFinding;
use Elcreator\aFina\Setup\SetupResult;
use Elcreator\aFina\Setup\SetupRole;
use Elcreator\aFina\Setup\SetupStatus;
use Elcreator\aFina\Setup\SetupTarget;
use Elcreator\aFina\Support\Label;

/** Decisions nobody has taken: those the package names, and settings that explain a choice and have no value. */
final class DecisionsCheck extends ConnectionKernelCheck
{
    public function key(): string
    {
        return 'decisions';
    }

    protected function inspect(Connection $connection): SetupResult
    {
        [$setup, $silent] = $this->described($connection, 'questions', 'decisions_undeclared');
        $questions = $setup->questions ?? [];
        $findings = array_map(static fn (OpenQuestion $q) => self::question($q, $connection), $questions);
        $asked = array_map(static fn (OpenQuestion $q) => (string) $q->id, $questions);
        $schema = $this->app->bound(ConnectionSources::class) ? $this->app->make(ConnectionSources::class)->schema($connection->provider()) : null;

        foreach ($schema?->publicFields() ?? [] as $field) {
            $id = self::open($field, $connection) ? self::id($connection, $field) : null;

            if ($id !== null && !in_array((string) $id, $asked, true)) {
                $findings[] = $this->finding(SetupStatus::ATTENTION, 'setting_open', true, ['setting' => Label::resolve($this->app, $field->label, $field->key)],
                    SetupTarget::setting($id, $connection->id()), $field->guide->advice === '' ? SetupRole::MANAGER : SetupRole::ACCOUNTANT, (string) $id);
            }
        }

        $silent === null || $findings[] = $silent;

        return SetupResult::of($findings, 'aFina::setup.ok_decisions');
    }

    private static function question(OpenQuestion $q, Connection $connection): SetupFinding
    {
        return new SetupFinding($q->blocks ? SetupStatus::BLOCKED : SetupStatus::ATTENTION, 'decision_open', $q->text, $q->affects === '' ? 'aFina::setup.affects_decisions' : $q->affects,
            !$q->blocks, $q->who, 'aFina::setup.decision_open_action', $q->target ?? SetupTarget::setting($q->id, $connection->id()), [], $q->deadline, $q->deadlineSource, (string) $q->id);
    }

    /** An unticked checkbox is an answer, and the form starts with a declared default; anything else left empty is not. */
    private static function open(ConnectionField $field, Connection $connection): bool
    {
        return $field->guide !== null && ($field->guide->choices !== [] || $field->guide->advice !== '') && $field->type !== 'bool'
            && $field->default === null && in_array($connection->config()[$field->key] ?? null, [null, '', []], true);
    }

    private static function id(Connection $connection, ConnectionField $field): ?SettingId
    {
        try {
            return SettingId::connection($connection->provider(), $field->key);
        } catch (GuidanceException) {
            return null;
        }
    }
}
