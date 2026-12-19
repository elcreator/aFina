<?php

namespace Elcreator\aFina\Settings;

/**
 * One kind of setting that is previewed, dated and kept in the history: connection settings and mappings in the
 * kernel, others from packages, registered in {@see SettingKinds}. A kind whose values have no table of their own
 * extends {@see StoredSettingKind}.
 */
interface SettingKind
{
    /** Stable id, such as `connection`. */
    public function kind(): string;

    /**
     * The setting as stored now. With $lock the caller is in a transaction and the row stays locked until its end.
     * A setting that does not exist is a state with the value null, not an error.
     */
    public function read(SettingKey $key, bool $lock = false): SettingState;

    /**
     * The value to store for a proposed one, or a refusal. Writes nothing.
     *
     * @param mixed $value null to remove the setting
     * @param bool $remote whether a connected service may be asked; false at activation, which must not depend on one
     * @throws SettingException INVALID, with a message for the operator that holds no secret
     */
    public function validate(SettingKey $key, mixed $value, SettingState $current, bool $remote): mixed;

    /**
     * Stores a validated value inside the caller's transaction, only over $current->version, and records the version
     * with {@see SettingRecorder} and $decision. It must not queue, wake or publish anything.
     *
     * @throws SettingException STALE when the setting moved
     */
    public function write(SettingKey $key, mixed $value, SettingState $current, SettingDecision $decision): void;

    /** After the commit, for a check of the new setting. A failure is logged and undoes nothing. */
    public function applied(SettingKey $key, SettingDecision $decision): void;

    /**
     * The settings looked at regularly for changes made outside aFina. Leave out kinds with thousands of them: those
     * are compared when they are next used or changed.
     *
     * @return iterable<SettingKey>
     */
    public function watched(): iterable;
}
