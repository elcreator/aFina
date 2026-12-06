<?php

namespace Elcreator\aFina\Security;

/**
 * EVO manager permissions of the kernel. Managing aFina does not include refund or
 * capture: those are separate keys, granted explicitly. Workers and commands check
 * them against the stored role, never a browser session or caller-supplied flags.
 */
final class Permissions
{
    public const GROUP = 'aFina';

    public const VIEW = 'afina_view';
    public const MANAGE = 'afina_manage';
    public const REFUND = 'afina_refund';
    public const CAPTURE = 'afina_capture';

    /** @var array<string, array{name: string, lang_key: string}> */
    public const ALL = [
        self::VIEW => ['name' => 'View aFina', 'lang_key' => 'aFina::global.permission_view'],
        self::MANAGE => ['name' => 'Manage aFina', 'lang_key' => 'aFina::global.permission_manage'],
        self::REFUND => ['name' => 'Refund payments through aFina', 'lang_key' => 'aFina::global.permission_refund'],
        self::CAPTURE => ['name' => 'Capture payments through aFina', 'lang_key' => 'aFina::global.permission_capture'],
    ];

    /** What the Administrator role gets on install; financial keys stay an explicit grant. */
    public const ADMINISTRATOR_DEFAULTS = [self::VIEW, self::MANAGE];
}
