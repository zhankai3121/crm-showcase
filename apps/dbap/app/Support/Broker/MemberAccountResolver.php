<?php

namespace App\Support\Broker;

use App\Models\Member;
use App\Models\MemberBrokerAccount;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\AbstractUser;
use Laravel\Socialite\Contracts\User as BrokerIdentity;

/**
 * 決定一個 broker 身分登入成哪位會員。規則(照 broker 套件 AccountResolver,只收緊不放寬):
 *  1. 身分已綁定                 → 那位會員
 *  2. 會員已登入(綁定流程)       → 綁到他自己
 *  3. broker 的 email 未驗證      → 拒絕(在查會員之前拒,不透露該 email 是否註冊)
 *  4. 有同 email 的會員           → 一律要求先用密碼登入再手動綁定:members 沒有 email 驗證欄位,
 *                                    email 是後台人員輸入的,不能當作「會員本人證明過」(防預先佔用接管)
 *  5. 沒有對應會員                → 拒絕。會員由後台開立,本站不開放自助註冊(套件預設會自動建立)
 */
class MemberAccountResolver
{
    /** @throws LinkRefused */
    public function resolve(BrokerIdentity $identity, ?Member $current): Member
    {
        $sub = (string) $identity->getId();
        if ($sub === '') {
            throw new LinkRefused(LinkRefused::INCOMPLETE_IDENTITY);
        }

        return DB::transaction(function () use ($identity, $current, $sub): Member {
            $account = MemberBrokerAccount::where('sub', $sub)->first();

            if ($account !== null) {
                if ($current !== null && $current->id !== $account->member_id) {
                    throw new LinkRefused(LinkRefused::LINKED_TO_ANOTHER_MEMBER);
                }

                return $account->member()->sole();
            }

            if ($current !== null) {
                if ($this->isLinked($current)) {
                    throw new LinkRefused(LinkRefused::MEMBER_HAS_ANOTHER_LINK);
                }
                MemberBrokerAccount::create(['member_id' => $current->id, 'sub' => $sub]);

                return $current;
            }

            $email = $identity->getEmail();
            if (! is_string($email) || $email === '') {
                throw new LinkRefused(LinkRefused::INCOMPLETE_IDENTITY);
            }

            // 只認布林 true:字串 "true"、1 都不算;拿不到原始 claims 也算未驗證。
            $raw = $identity instanceof AbstractUser ? $identity->getRaw() : [];
            if (($raw['email_verified'] ?? false) !== true) {
                throw new LinkRefused(LinkRefused::UNVERIFIED_EMAIL);
            }

            throw new LinkRefused(Member::where('email', $email)->exists()
                ? LinkRefused::MANUAL_LINK_REQUIRED
                : LinkRefused::NO_ACCOUNT);
        });
    }

    /** @throws LinkRefused */
    public function unlink(Member $member): void
    {
        // 沒有密碼 = Google 是唯一登入方式,解綁就再也進不來。
        if ($member->password === null) {
            throw new LinkRefused(LinkRefused::LAST_SIGN_IN_METHOD);
        }

        MemberBrokerAccount::where('member_id', $member->id)->delete();
    }

    public function isLinked(Member $member): bool
    {
        return MemberBrokerAccount::where('member_id', $member->id)->exists();
    }
}
