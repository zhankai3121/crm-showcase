<?php

namespace App\Console\Commands;

use App\Services\PermissionCatalog;
use Illuminate\Console\Command;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * 同步 config/permissions.php 的權限目錄到 spatie。
 * 冪等:firstOrCreate。新功能加進 config 後跑這個即可。owner 永遠拿到全部權限。
 */
class SyncPermissions extends Command
{
    protected $signature = 'permissions:sync {--prune : 移除目錄外的舊權限}';

    protected $description = '把權限目錄(config/permissions.php)同步到資料庫,並確保 owner 擁有全部';

    public function handle(): int
    {
        $catalog = PermissionCatalog::all();

        foreach ($catalog as $name) {
            Permission::findOrCreate($name, 'web');
        }

        // owner = 超管,持有全部權限(另有 Gate::before bypass,這裡讓 getAllPermissions 也完整)。
        $owner = Role::findOrCreate('owner', 'web');
        $owner->syncPermissions($catalog);

        if ($this->option('prune')) {
            $removed = Permission::whereNotIn('name', $catalog)->where('guard_name', 'web')->delete();
            $this->info("已移除 {$removed} 個目錄外權限。");
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->info('權限同步完成:'.count($catalog).' 個權限,owner 已全持有。');

        return self::SUCCESS;
    }
}
