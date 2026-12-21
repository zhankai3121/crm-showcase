<?php

namespace App\Console\Commands;

use App\Models\Agent;
use App\Services\AuditLogger;
use App\Support\SessionRegistry;
use Illuminate\Console\Command;

/**
 * 管理員遺失 2FA 裝置、也沒有備援碼時的救援(RUNBOOK §5.5)。
 *
 * 清掉 2FA、踢掉所有 session、留稽核。對方用密碼登入後,若角色被要求 2FA
 * (AUTH_REQUIRE_2FA_ROLES)會被鎖在帳號設定直到重新啟用——不會因此留下一個沒有 2FA 的 owner。
 * 只能在主機上跑(需要 shell),這本身就是第二道身分確認:先確認求助的人真的是本人。
 */
class ResetAgentTwoFactor extends Command
{
    protected $signature = 'agent:reset-2fa {account : 管理員帳號(登入用的 email / 帳號)}';

    protected $description = 'Reset an admin\'s 2FA (lost device, no recovery codes) and revoke their sessions';

    public function handle(): int
    {
        $account = $this->argument('account');
        $agent = is_string($account) ? Agent::query()->where('email', $account)->first() : null;
        if ($agent === null) {
            $this->error('找不到這個管理員帳號。');

            return self::FAILURE;
        }

        $agent->forceFill([
            'totp_secret' => null,
            'totp_confirmed_at' => null,
            'totp_recovery_codes' => null,
        ])->save();

        $killed = SessionRegistry::flushFor('web', $agent->id);

        AuditLogger::record('agent.2fa_reset', $agent, ['via' => 'cli', 'sessions_revoked' => $killed], null);

        $this->info("已重設 {$agent->email} 的兩步驟驗證,並撤銷 {$killed} 個 session。請對方用密碼登入後立刻重新啟用。");

        return self::SUCCESS;
    }
}
