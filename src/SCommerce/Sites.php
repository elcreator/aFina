<?php

namespace Elcreator\aFina\SCommerce;

/** The sites of this installation: `default`, and those of sMultisite when it is installed. */
final class Sites
{
    /**
     * Names by the key an order carries as its domain, in lower case as the rules compare it.
     *
     * @return array<string, string>
     */
    public static function names(): array
    {
        $names = ['default' => 'default'];
        $model = 'Seiger\sMultisite\Models\sMultisite';

        if (!class_exists($model)) {
            return $names;
        }

        try {
            foreach ($model::query()->pluck('domain', 'key') as $key => $domain) {
                $key = strtolower(trim((string) $key));
                $key === '' || $names[$key] = trim((string) $domain) === '' ? $key : "{$key} ({$domain})";
            }
        } catch (\Throwable) {
            // Installed without its table: every order belongs to the default site.
        }

        return $names;
    }
}
