<?php

namespace App\Console\Commands;

use App\Models\Agent;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * APP_KEY 輪換的第二步:把用舊金鑰加密的欄位改用新金鑰重新加密(RUNBOOK §5.6)。
 *
 * 流程:APP_KEY 換新、舊的放進 APP_PREVIOUS_KEYS(Laravel 解密時會逐一嘗試)→ 重啟 → 跑這支
 * → 確認成功後才能把 APP_PREVIOUS_KEYS 拿掉。少了這支,拿掉舊金鑰那一刻所有人的 2FA 都解不開。
 *
 * 為什麼不用 model->save():encrypted cast 在「解密後值相同」時不算 dirty,save() 什麼都不會寫。
 * 所以先全部解密到記憶體(任何一筆解不開就整批不寫),再用交易逐筆寫回密文。
 */
class ReencryptSecrets extends Command
{
    protected $signature = 'secrets:reencrypt {--dry-run : 只檢查能不能全部解開,不寫入}';

    protected $description = 'Re-encrypt encrypted columns with the current APP_KEY (after APP_KEY rotation)';

    public function handle(): int
    {
        $rows = [];

        try {
            Agent::query()
                ->where(fn ($q) => $q->whereNotNull('totp_secret')->orWhereNotNull('totp_recovery_codes'))
                ->orderBy('id')
                ->each(function (Agent $agent) use (&$rows): void {
                    $rows[$agent->id] = [
                        'totp_secret' => $agent->totp_secret === null ? null : Crypt::encryptString($agent->totp_secret),
                        'totp_recovery_codes' => $agent->totp_recovery_codes === null
                            ? null
                            : Crypt::encryptString((string) json_encode($agent->totp_recovery_codes)),
                    ];
                });
        } catch (DecryptException) {
            $this->error('有欄位解不開:APP_PREVIOUS_KEYS 裡沒有當初加密用的舊金鑰?沒有寫入任何資料。');

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $this->info('檢查通過:'.count($rows).' 個管理員的加密欄位都能用目前的金鑰組解開(未寫入)。');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($rows): void {
            foreach ($rows as $id => $columns) {
                DB::table('agents')->where('id', $id)->update($columns);
            }
        });

        $this->info('已用目前的 APP_KEY 重新加密 '.count($rows).' 個管理員的 2FA 欄位。確認登入正常後即可移除 APP_PREVIOUS_KEYS。');

        return self::SUCCESS;
    }
}
