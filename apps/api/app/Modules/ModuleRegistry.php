<?php

namespace App\Modules;

/**
 * 已註冊的功能模組清單。新增整合 = 在這裡多 new 一個。
 * GET /internal/features/manifest 由此產出;dbap features:sync 拉去 upsert。
 */
class ModuleRegistry
{
    /** @var array<string, FeatureModule> */
    private array $modules = [];

    public function __construct()
    {
        foreach ([new EchoModule, new EchoAsyncModule] as $module) {
            $this->modules[$module->code()] = $module;
        }
    }

    public function find(string $code): ?FeatureModule
    {
        return $this->modules[$code] ?? null;
    }

    /** @return list<array> 所有模組的 manifest(給 dbap 同步)。 */
    public function manifests(): array
    {
        return array_values(array_map(fn (FeatureModule $m) => $m->manifest(), $this->modules));
    }
}
