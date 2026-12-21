<?php

namespace App\Services;

/**
 * 讀 config/permissions.php 的權限目錄。展開成扁平權限名清單、提供前端用的結構與範本。
 */
class PermissionCatalog
{
    /** @return list<string> 全部權限名(如 members.view、members.manage)。 */
    public static function all(): array
    {
        $out = [];
        foreach (config('permissions.modules') as $module => $def) {
            foreach ($def['abilities'] as $ability) {
                $out[] = "{$module}.{$ability}";
            }
        }

        return $out;
    }

    /** 某範本展開後的權限名;未知範本回空陣列。 @return list<string> */
    public static function template(string $name): array
    {
        return config("permissions.templates.{$name}.permissions", []);
    }

    /** 給前端畫權限矩陣用的結構:modules（含 label/abilities）+ ability_labels + templates。 */
    public static function forFront(): array
    {
        return [
            'modules' => config('permissions.modules'),
            'ability_labels' => config('permissions.ability_labels'),
            'templates' => collect(config('permissions.templates'))
                ->map(fn ($t, $key) => ['key' => $key, 'label' => $t['label'], 'permissions' => $t['permissions']])
                ->values(),
        ];
    }
}
