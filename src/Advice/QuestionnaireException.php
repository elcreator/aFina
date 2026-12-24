<?php

namespace Elcreator\aFina\Advice;

/** Why a questionnaire call was refused. Nothing is stored when it is thrown. */
final class QuestionnaireException extends \RuntimeException
{
    /** No such request, or not one for this account: the two look the same. */
    public const NOT_FOUND = 'not_found';
    /** Revoked, expired, being changed by the owner, or its connection is not the one it was drafted for. */
    public const CLOSED = 'closed';
    /** The request or what it shows changed since it was read: read it again. */
    public const STALE = 'stale';
    /** The setting or the question changed since it was asked: the answer no longer fits. */
    public const OUTDATED = 'outdated';
    public const INVALID = 'invalid';
    /** Undoing would overwrite a later edit of the setting: the edit is kept and nothing changes. */
    public const EDITED_LATER = 'edited_later';
    /** Whoever gave the answer reviews it: another person who manages aFina decides on it. */
    public const OWN_ANSWER = 'own_answer';

    /**
     * @param ?string $key lang key of the message, for screens that translate it
     * @param array<string, scalar> $params of that message, such as the time a retry is possible
     */
    public function __construct(public readonly string $reason, string $message, public readonly ?string $key = null, public readonly array $params = [])
    {
        parent::__construct($message);
    }
}
