<?php

namespace Elcreator\aFina\Manager;

use Illuminate\Container\Container;

/**
 * What the manager around the module page offers: the session's CSRF token and, on Evolution 3.6+
 * with evo-ui, its theme (the page then lives in evo-ui's shell). On 3.5 the page is a standalone
 * document with its own plain styles.
 */
final class Shell
{
    /** The token VerifyCsrfToken compares with: the manager session's `_token`. Empty without a session (and so refused). */
    public static function csrfToken(): string
    {
        try {
            if (function_exists('csrf_token')) {
                return (string) csrf_token();
            }
        } catch (\Throwable) {
            // No session store: fall through.
        }

        return isset($_SESSION['_token']) && is_string($_SESSION['_token']) ? $_SESSION['_token'] : '';
    }

    /** @return array{classes: string, theme: string, mode: string, background: string}|null */
    public static function evoTheme(): ?array
    {
        try {
            $app = Container::getInstance();

            if (!class_exists('EvoUI\Support\ManagerContext') || !$app->bound('view') || !$app->make('view')->exists('evo::partials.assets')) {
                return null;
            }

            $manager = $app->make('EvoUI\Support\ManagerContext');
            $theme = (string) $manager->theme();

            return [
                'classes' => (string) $manager->themeClasses($theme),
                'theme' => $theme,
                'mode' => (string) $manager->themeMode($theme),
                'background' => (string) $manager->themeBackground($theme),
            ];
        } catch (\Throwable) {
            return null;
        }
    }
}
