<?php

namespace Tests\Feature\Member;

use App\Models\Member;
use App\Models\MemberBrokerAccount;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\TestCase;

/**
 * 會員「使用 Google 登入」(經 OAuth broker)。斷言移植自 broker 的 integrate-oauth-broker
 * 測試範本;本站規則較嚴(不自動建會員、同 email 一律手動綁定),對應處改成更嚴的斷言。
 */
class BrokerSignInTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'broker.base_url' => 'http://localhost:8100',
            'broker.internal_url' => 'http://host.docker.internal:8100',
            'broker.client_id' => 'test-client',
            'broker.client_secret' => 'test-secret',
            // 與測試請求同網域,BrokerLogin 才會放行。
            'broker.redirect' => url('/member/auth/broker/callback'),
        ]);
    }

    private function fakeIdentity(string $sub, string $email, mixed $verified = true): void
    {
        Socialite::fake('broker', (new SocialiteUser)
            ->setRaw(['sub' => $sub, 'email' => $email, 'email_verified' => $verified, 'name' => 'Broker User'])
            ->map(['id' => $sub, 'email' => $email, 'name' => 'Broker User']));
    }

    private function link(Member $member, string $sub): void
    {
        MemberBrokerAccount::create(['member_id' => $member->id, 'sub' => $sub]);
    }

    public function test_登入頁依設定與來源網域決定是否提供_google_登入(): void
    {
        $this->getJson('/member/branding')->assertOk()->assertJsonPath('google_login', true);

        // 從別的網域(例如對外 tunnel 網域)來:callback 回不到這裡,不顯示。
        $this->getJson('http://crm-member.example.com/member/branding')->assertJsonPath('google_login', false);

        config(['broker.client_secret' => null]);
        $this->getJson('/member/branding')->assertJsonPath('google_login', false);
        $this->get('/member/auth/broker/redirect')->assertNotFound();
        $this->get('/member/auth/broker/callback')->assertNotFound();
    }

    public function test_redirect_導向_broker_授權頁且強制_pkce_s256(): void
    {
        $location = $this->get('/member/auth/broker/redirect')->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith('http://localhost:8100/oauth/authorize?', (string) $location);
        parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(url('/member/auth/broker/callback'), $query['redirect_uri']);
    }

    public function test_已綁定的身分直接登入該會員(): void
    {
        $member = Member::factory()->create();
        $this->link($member, 'sub-linked');
        $this->fakeIdentity('sub-linked', 'whatever@example.com');

        $this->get('/member/auth/broker/callback')
            ->assertRedirect(url('/'))
            ->assertCookie('crm_signed_in_member', '1', encrypted: false);

        $this->assertAuthenticatedAs($member, 'member');
        $this->assertGuest('web'); // 絕不登入成後台 Agent
    }

    public function test_同_email_的既有會員不自動綁定_要求先密碼登入(): void
    {
        $existing = Member::factory()->create(['email' => 'victim@example.com']);
        $this->fakeIdentity('sub-attacker', 'victim@example.com');

        $this->get('/member/auth/broker/callback')
            ->assertRedirect(url('/login?broker_error=MANUAL_LINK_REQUIRED'));

        $this->assertGuest('member');
        $this->assertFalse(MemberBrokerAccount::where('member_id', $existing->id)->exists());
    }

    public function test_沒有對應會員時不自動建立(): void
    {
        $this->fakeIdentity('sub-new', 'new-member@example.com');

        $this->get('/member/auth/broker/callback')->assertRedirect(url('/login?broker_error=NO_ACCOUNT'));

        $this->assertGuest('member');
        $this->assertFalse(Member::where('email', 'new-member@example.com')->exists());
        $this->assertSame(0, MemberBrokerAccount::count());
    }

    public function test_broker_email_未驗證_不論是否註冊都回同一個拒絕(): void
    {
        Member::factory()->create(['email' => 'taken@example.com']);

        // 只認布林 true:字串 "true" 也算未驗證。
        foreach (['taken@example.com' => false, 'free@example.com' => 'true'] as $email => $verified) {
            $this->fakeIdentity('sub-'.$email, $email, $verified);

            $this->get('/member/auth/broker/callback')
                ->assertRedirect(url('/login?broker_error=UNVERIFIED_EMAIL'));
        }

        $this->assertGuest('member');
    }

    public function test_身分缺_sub_或_email_時拒絕(): void
    {
        foreach ([['', 'someone@example.com'], ['sub-no-email', '']] as [$sub, $email]) {
            $this->fakeIdentity($sub, $email);

            $this->get('/member/auth/broker/callback')
                ->assertRedirect(url('/login?broker_error=INCOMPLETE_IDENTITY'));
        }

        $this->assertGuest('member');
        $this->assertSame(0, MemberBrokerAccount::count());
    }

    public function test_非_active_會員不放行(): void
    {
        $member = Member::factory()->suspended()->create();
        $this->link($member, 'sub-suspended');
        $this->fakeIdentity('sub-suspended', $member->email);

        $this->get('/member/auth/broker/callback')->assertRedirect(url('/login?broker_error=INACTIVE'));

        $this->assertGuest('member');
    }

    public function test_已登入會員可綁定與解除綁定(): void
    {
        $member = Member::factory()->create();
        $this->fakeIdentity('sub-link', 'other@example.com');

        $this->actingAs($member, 'member')->get('/member/auth/broker/callback')
            ->assertRedirect(url('/?broker=linked'));
        $this->assertTrue(MemberBrokerAccount::where('member_id', $member->id)->where('sub', 'sub-link')->exists());
        $this->getJson('/member/me')->assertJsonPath('member.google_linked', true);

        $this->deleteJson('/member/account/broker')->assertOk();
        $this->assertFalse(MemberBrokerAccount::where('member_id', $member->id)->exists());
        $this->getJson('/member/me')->assertJsonPath('member.google_linked', false);
    }

    public function test_身分已綁其他會員時拒絕綁定(): void
    {
        $owner = Member::factory()->create();
        $this->link($owner, 'sub-taken');
        $other = Member::factory()->create();
        $this->fakeIdentity('sub-taken', $owner->email);

        $this->actingAs($other, 'member')->get('/member/auth/broker/callback')
            ->assertRedirect(url('/?broker_error=LINKED_TO_ANOTHER_MEMBER'));

        $this->assertFalse(MemberBrokerAccount::where('member_id', $other->id)->exists());
    }

    public function test_已綁定時不能再綁第二個身分(): void
    {
        $member = Member::factory()->create();
        $this->link($member, 'sub-first');
        $this->fakeIdentity('sub-second', 'second@example.com');

        $this->actingAs($member, 'member')->get('/member/auth/broker/callback')
            ->assertRedirect(url('/?broker_error=MEMBER_HAS_ANOTHER_LINK'));

        $this->assertSame(['sub-first'], MemberBrokerAccount::where('member_id', $member->id)->pluck('sub')->all());
    }

    public function test_沒有密碼的會員不能解除綁定(): void
    {
        $member = Member::factory()->create(['password' => null]);
        $this->link($member, 'sub-only');

        $this->actingAs($member, 'member')->deleteJson('/member/account/broker')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'LAST_SIGN_IN_METHOD');

        $this->assertTrue(MemberBrokerAccount::where('member_id', $member->id)->exists());
    }

    public function test_解除綁定需要登入(): void
    {
        $this->deleteJson('/member/account/broker')->assertUnauthorized();
    }
}
