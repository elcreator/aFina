<?php

namespace Elcreator\aFina\Security;

/**
 * EVO manager permissions of the kernel. Managing aFina does not include refund or
 * capture: those are separate keys, granted explicitly. Workers and commands check
 * them against the stored role, never a browser session or caller-supplied flags.
 * Viewing aFina shows legal documents without their files; downloading a file, which
 * holds the buyer's data, needs the documents key as well.
 */
final class Permissions
{
    public const GROUP = 'aFina';

    public const VIEW = 'afina_view';
    public const MANAGE = 'afina_manage';
    public const REFUND = 'afina_refund';
    public const CAPTURE = 'afina_capture';
    public const DOCUMENTS = 'afina_documents_view';
    /** Answering the questions an owner shared with this account, and nothing else of aFina. */
    public const ADVICE_ANSWER = 'afina_advice_answer';
    /** Sending an adjustment that an agent decided before its hold ends. For people only, besides MANAGE. */
    public const RELEASE = 'afina_release';

    /** @var array<string, array{name: string, lang_key: string}> */
    public const ALL = [
        self::VIEW => ['name' => 'View aFina', 'lang_key' => 'aFina::global.permission_view'],
        self::MANAGE => ['name' => 'Manage aFina', 'lang_key' => 'aFina::global.permission_manage'],
        self::REFUND => ['name' => 'Refund payments through aFina', 'lang_key' => 'aFina::global.permission_refund'],
        self::CAPTURE => ['name' => 'Capture payments through aFina', 'lang_key' => 'aFina::global.permission_capture'],
        self::DOCUMENTS => ['name' => 'Download legal documents in aFina', 'lang_key' => 'aFina::global.permission_documents'],
        self::ADVICE_ANSWER => ['name' => 'Answer questions shared by the owner in aFina', 'lang_key' => 'aFina::global.permission_advice_answer'],
        self::RELEASE => ['name' => 'Release held adjustments of agents in aFina', 'lang_key' => 'aFina::global.permission_release'],
    ];

    /** What the Administrator role gets on install; financial keys and the release of a hold stay an explicit grant. */
    public const ADMINISTRATOR_DEFAULTS = [self::VIEW, self::MANAGE, self::DOCUMENTS];
}
