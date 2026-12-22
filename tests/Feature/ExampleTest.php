<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Mail\CustomerLifecycleMail;
use App\Services\CustomerEmailNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    private function confirmStamp(int $customerId): \Illuminate\Testing\TestResponse
    {
        $pending = $this->postJson("/admin/customers/{$customerId}/stamp/pending")->assertOk();

        return $this->postJson("/admin/customers/{$customerId}/stamp/confirm", [
            'confirmation_token' => $pending->json('confirmation_token'),
        ]);
    }

    /**
     * A basic test example.
     */
    public function test_visitors_are_sent_to_the_staff_login(): void
    {
        $response = $this->get('/');

        $response->assertOk()->assertSee('Start earning rewards');
    }

    public function test_admin_can_open_dashboard_but_staff_and_visitors_cannot(): void
    {
        $this->get('/admin/dashboard')->assertRedirect('/admin/login');
        $this->actingAs(\App\Models\User::factory()->create(['role' => 'staff']))->get('/admin/dashboard')->assertForbidden();
        $this->actingAs(\App\Models\User::factory()->create(['role' => 'admin']))->get('/admin/dashboard')->assertOk();
    }

    public function test_staff_login_redirects_to_scanner_and_logout_invalidates_access(): void
    {
        $staff = \App\Models\User::factory()->create(['role' => 'staff']);
        $this->withSession(['url.intended' => route('dashboard')])
            ->post('/admin/login', ['email' => $staff->email, 'password' => 'password'])
            ->assertRedirect(route('scanner'));

        $this->post('/admin/logout')->assertRedirect(route('login'));
        $this->get('/admin/scanner')->assertRedirect(route('login'));
    }

    public function test_stamp_changes_are_recorded_and_enforce_the_ten_stamp_limit(): void
    {
        $staff=\App\Models\User::factory()->create(['role'=>'admin']);
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-0001','full_name'=>'Test Customer']);
        $this->actingAs($staff);
        $this->confirmStamp($customer->id)->assertOk();
        $cycle=\App\Models\StampCycle::where('customer_id',$customer->id)->where('cycle_number',1)->firstOrFail();
        $this->assertDatabaseHas('stamp_transactions',['customer_id'=>$customer->id,'stamp_cycle_id'=>$cycle->id,'quantity'=>1,'new_balance'=>1]);
        $this->assertDatabaseHas('stamp_cycles',['customer_id'=>$customer->id,'cycle_number'=>1,'active_stamp_count'=>1]);
        $customer->update(['active_stamps'=>10]);
        $this->postJson("/admin/customers/{$customer->id}/stamp/pending")->assertUnprocessable();
        $this->assertSame(10,$customer->fresh()->active_stamps);
    }

    public function test_stamp_addition_is_pending_until_done_confirms_it(): void
    {
        Mail::fake();
        $staff = \App\Models\User::factory()->create();
        $customer = \App\Models\Customer::create([
            'customer_code' => 'ORN-PEND01', 'full_name' => 'Pending Stamp',
            'first_name' => 'Pending', 'email' => 'pending@example.com',
        ]);

        $this->actingAs($staff);
        $pending = $this->postJson("/admin/customers/{$customer->id}/stamp/pending")
            ->assertOk()->assertJsonPath('pending', true);

        $this->assertSame(0, $customer->fresh()->active_stamps);
        $this->assertDatabaseCount('stamp_transactions', 0);
        $this->assertDatabaseCount('customer_email_notifications', 0);
        Mail::assertNothingQueued();

        $this->postJson("/admin/customers/{$customer->id}/stamp/cancel")->assertOk();
        $this->postJson("/admin/customers/{$customer->id}/stamp/confirm", [
            'confirmation_token' => $pending->json('confirmation_token'),
        ])->assertStatus(409);
        $this->assertSame(0, $customer->fresh()->active_stamps);
        $this->assertDatabaseCount('stamp_transactions', 0);
        Mail::assertNothingQueued();
    }

    public function test_confirmation_commits_one_stamp_and_only_then_queues_stamp_email(): void
    {
        Mail::fake();
        $staff = \App\Models\User::factory()->create();
        $customer = \App\Models\Customer::create([
            'customer_code' => 'ORN-PEND02', 'full_name' => 'Confirmed Stamp',
            'first_name' => 'Confirmed', 'email' => 'confirmed@example.com',
        ]);
        $this->actingAs($staff);
        $pending = $this->postJson("/admin/customers/{$customer->id}/stamp/pending")->assertOk();
        Mail::assertNothingQueued();

        $payload = ['confirmation_token' => $pending->json('confirmation_token')];
        $this->postJson("/admin/customers/{$customer->id}/stamp/confirm", $payload)
            ->assertOk()->assertJsonPath('customer.stamps', 1);
        $this->postJson("/admin/customers/{$customer->id}/stamp/confirm", $payload)->assertStatus(409);

        $this->assertSame(1, $customer->fresh()->active_stamps);
        $this->assertDatabaseCount('stamp_transactions', 1);
        Mail::assertQueued(CustomerLifecycleMail::class, fn ($mail) => $mail->notificationType === 'stamp_updated' && $mail->stampCount === 1);
    }

    public function test_failed_pending_stamp_confirmation_does_not_change_balance_or_history(): void
    {
        Mail::fake();
        $staff = \App\Models\User::factory()->create();
        $customer = \App\Models\Customer::create(['customer_code' => 'ORN-PEND03', 'full_name' => 'Failed Confirm', 'active_stamps' => 9]);
        $this->actingAs($staff);
        $pending = $this->postJson("/admin/customers/{$customer->id}/stamp/pending")->assertOk();

        $customer->update(['active_stamps' => 10]);
        $this->postJson("/admin/customers/{$customer->id}/stamp/confirm", [
            'confirmation_token' => $pending->json('confirmation_token'),
        ])->assertUnprocessable();

        $this->assertSame(10, $customer->fresh()->active_stamps);
        $this->assertDatabaseCount('stamp_transactions', 0);
        Mail::assertNothingQueued();
    }

    public function test_add_stamp_cannot_be_committed_through_the_legacy_immediate_endpoint(): void
    {
        $staff = \App\Models\User::factory()->create();
        $customer = \App\Models\Customer::create(['customer_code' => 'ORN-PEND04', 'full_name' => 'Guarded Add']);

        $this->actingAs($staff)->postJson("/admin/customers/{$customer->id}/stamp", [
            'action' => 'add', 'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertUnprocessable();

        $this->assertSame(0, $customer->fresh()->active_stamps);
        $this->assertDatabaseCount('stamp_transactions', 0);
    }

    public function test_staff_can_void_one_stamp_without_a_reason(): void
    {
        $staff=\App\Models\User::factory()->create(['role'=>'admin']);
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-0005','full_name'=>'Void Customer','active_stamps'=>2]);
        $this->actingAs($staff)->postJson('/admin/customers/'.$customer->id.'/stamp',['action'=>'void','idempotency_key'=>(string)\Illuminate\Support\Str::uuid()])->assertOk()->assertJsonPath('customer.stamps',1)->assertJsonPath('message','Stamp Voided: 1/10');
        $this->assertDatabaseHas('stamp_transactions',['customer_id'=>$customer->id,'transaction_type'=>'stamp_voided','quantity'=>1,'previous_balance'=>2,'new_balance'=>1,'reason'=>null]);
        $this->assertDatabaseHas('stamp_cycles',['customer_id'=>$customer->id,'cycle_number'=>1,'active_stamp_count'=>1]);
    }

    public function test_reward_cycle_keeps_rewards_and_resets_only_after_coffee_redemption(): void
    {
        $staff=\App\Models\User::factory()->create(['role'=>'admin']);
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-0002','full_name'=>'Reward Customer','active_stamps'=>10]);
        $token=$customer->qr_token;
        $this->actingAs($staff)->postJson("/admin/customers/{$customer->id}/redeem",['reward'=>'Free Coffee'])->assertUnprocessable();
        $this->assertSame(10,$customer->fresh()->active_stamps);
        $this->assertSame(1,$customer->fresh()->cycle_number);
        $this->assertSame(0,$customer->redemptions()->count());
        $this->postJson("/admin/customers/{$customer->id}/redeem",['reward'=>'Free Upsize'])->assertOk();
        $this->assertSame(10,$customer->fresh()->active_stamps,'Free Upsize must not reset the active stamp count.');
        $this->postJson("/admin/customers/{$customer->id}/redeem",['reward'=>'Free Upsize'])->assertUnprocessable();
        $this->assertSame(10,$customer->fresh()->active_stamps);
        $this->assertSame(1,$customer->redemptions()->count());
        $this->postJson("/admin/customers/{$customer->id}/redeem",['reward'=>'Free Coffee'])->assertOk();
        $this->assertSame(0,$customer->fresh()->active_stamps);
        $this->assertSame(2,$customer->fresh()->cycle_number);
        $this->assertSame($token,$customer->fresh()->qr_token);
        $this->assertDatabaseHas('reward_redemptions',['customer_id'=>$customer->id,'reward_name'=>'Free Upsize','cycle_number'=>1]);
        $rewardId=\App\Models\Reward::where('name','Free Upsize')->value('id');
        $cycleId=\App\Models\StampCycle::where('customer_id',$customer->id)->where('cycle_number',1)->value('id');
        $this->assertDatabaseHas('reward_redemptions',['customer_id'=>$customer->id,'reward_name'=>'Free Upsize','reward_id'=>$rewardId,'stamp_cycle_id'=>$cycleId]);
        $this->assertDatabaseHas('stamp_transactions',['customer_id'=>$customer->id,'transaction_type'=>'cycle_reset','quantity'=>0,'stamp_cycle_id'=>$cycleId]);
        $this->assertDatabaseHas('stamp_cycles',['customer_id'=>$customer->id,'cycle_number'=>1,'status'=>'completed']);
        $this->assertDatabaseHas('stamp_cycles',['customer_id'=>$customer->id,'cycle_number'=>2,'status'=>'active','active_stamp_count'=>0]);
    }

    public function test_customer_can_continue_with_same_permanent_qr_after_coffee_redemption_and_history_is_preserved(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Mail::fake();
        $staff=\App\Models\User::factory()->create();
        $qr='permanent-qr-after-coffee';
        $customer=\App\Models\Customer::create([
            'customer_code'=>'ORN-QRREUSE','full_name'=>'QR Reuse Customer','first_name'=>'QR','last_name'=>'Reuse',
            'email'=>'qr-reuse@example.com','active_stamps'=>10,'cycle_number'=>1,
            'qr_secret'=>$qr,'qr_token_hash'=>hash('sha256',$qr),
        ]);
        $cycle=$customer->cycles()->create(['cycle_number'=>1,'active_stamp_count'=>10,'started_at'=>now(),'status'=>'active']);
        $customer->transactions()->create([
            'staff_id'=>$staff->id,'stamp_cycle_id'=>$cycle->id,'transaction_type'=>'stamp_added',
            'quantity'=>1,'previous_balance'=>9,'new_balance'=>10,'reason'=>null,
            'idempotency_key'=>(string)\Illuminate\Support\Str::uuid(),'cycle_number'=>1,
        ]);

        $this->actingAs($staff)->postJson('/admin/customers/'.$customer->id.'/redeem',['reward'=>'Free Upsize'])->assertOk();
        $this->assertSame(10,$customer->fresh()->active_stamps);
        $this->postJson('/admin/customers/'.$customer->id.'/redeem',['reward'=>'Free Coffee'])->assertOk();
        $this->assertSame($qr,$customer->fresh()->qr_secret);
        $this->assertSame(hash('sha256',$qr),$customer->fresh()->qr_token_hash);

        $scanned=$this->getJson('/admin/scan/'.$qr)->assertOk()->assertJsonPath('stamps',0);
        $this->confirmStamp((int) $scanned->json('id'))->assertOk()->assertJsonPath('customer.stamps',1);
        for ($i=0; $i<4; $i++) {
            $this->confirmStamp($customer->id)->assertOk();
        }
        $this->getJson('/admin/scan/'.$qr)->assertOk()->assertJsonPath('stamps',5)->assertJsonPath('upsize',true);
        $this->postJson('/admin/customers/'.$customer->id.'/redeem',['reward'=>'Free Upsize'])->assertOk();
        $this->assertSame(5,$customer->fresh()->active_stamps);
        for ($i=0; $i<4; $i++) {
            $this->confirmStamp($customer->id)->assertOk();
        }
        $this->getJson('/admin/scan/'.$qr)->assertOk()->assertJsonPath('stamps',9)->assertJsonPath('coffee',false);
        $this->confirmStamp($customer->id)->assertOk();
        $this->getJson('/admin/scan/'.$qr)->assertOk()->assertJsonPath('stamps',10)->assertJsonPath('coffee',true);
        $this->postJson('/admin/customers/'.$customer->id.'/redeem',['reward'=>'Free Coffee'])->assertOk();
        $this->assertSame(3,$customer->fresh()->cycle_number);
        $this->assertSame(0,$customer->fresh()->active_stamps);
        $nextCycleScan=$this->getJson('/admin/scan/'.$qr)->assertOk()->assertJsonPath('stamps',0);
        $this->confirmStamp((int) $nextCycleScan->json('id'))->assertOk()->assertJsonPath('customer.stamps',1);

        $this->assertSame(1,$customer->fresh()->active_stamps);
        $this->assertDatabaseHas('stamp_transactions',['customer_id'=>$customer->id,'transaction_type'=>'stamp_added','previous_balance'=>9,'new_balance'=>10,'cycle_number'=>1]);
        $this->assertDatabaseHas('stamp_transactions',['customer_id'=>$customer->id,'transaction_type'=>'cycle_reset','previous_balance'=>10,'new_balance'=>0,'cycle_number'=>1]);
        $this->assertDatabaseHas('stamp_transactions',['customer_id'=>$customer->id,'transaction_type'=>'stamp_added','previous_balance'=>0,'new_balance'=>1,'cycle_number'=>2]);
        $this->assertDatabaseHas('reward_redemptions',['customer_id'=>$customer->id,'reward_name'=>'Free Upsize','cycle_number'=>1]);
        $this->assertDatabaseHas('reward_redemptions',['customer_id'=>$customer->id,'reward_name'=>'Free Coffee','cycle_number'=>1]);
        $this->assertSame(14,$customer->transactions()->count());
        $this->assertSame(4,$customer->redemptions()->count());

        $this->postJson('/admin/customers/'.$customer->id.'/redeem',['reward'=>'Free Coffee'])->assertUnprocessable();
        $this->assertSame(1,$customer->fresh()->active_stamps);
        $this->assertSame(2,$customer->transactions()->where('transaction_type','cycle_reset')->count());
        $this->assertSame(4,$customer->redemptions()->count());
    }

    public function test_failed_coffee_reset_rolls_back_redemption_cycle_and_email(): void
    {
        Mail::fake();
        $staff=\App\Models\User::factory()->create();
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-ROLLBK','full_name'=>'Rollback Coffee','first_name'=>'Rollback','email'=>'rollback-coffee@example.com','active_stamps'=>10]);
        $customer->cycles()->create(['cycle_number'=>1,'active_stamp_count'=>10,'started_at'=>now(),'status'=>'active']);
        $this->actingAs($staff)->postJson('/admin/customers/'.$customer->id.'/redeem',['reward'=>'Free Upsize'])->assertOk();
        DB::statement("CREATE TRIGGER fail_cycle_reset BEFORE INSERT ON stamp_transactions WHEN NEW.transaction_type = 'cycle_reset' BEGIN SELECT RAISE(ABORT, 'simulated reset failure'); END");
        $this->withoutExceptionHandling();

        try {
            $this->postJson('/admin/customers/'.$customer->id.'/redeem',['reward'=>'Free Coffee']);
            $this->fail('The simulated cycle reset database failure should escape the transaction.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertSame(10,$customer->fresh()->active_stamps);
            $this->assertSame(1,$customer->fresh()->cycle_number);
            $this->assertDatabaseMissing('stamp_cycles',['customer_id'=>$customer->id,'cycle_number'=>2]);
            $this->assertSame(1,$customer->redemptions()->count());
            $this->assertSame(0,$customer->transactions()->where('transaction_type','cycle_reset')->count());
            $this->assertDatabaseMissing('customer_email_notifications',['event_key'=>'reward-redeemed:2']);
            Mail::assertQueued(CustomerLifecycleMail::class,1);
        }
    }

    public function test_customer_profile_and_activity_pages_render(): void
    {
        $staff=\App\Models\User::factory()->create(['role'=>'admin']);
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-0003','full_name'=>'Profile Customer','active_stamps'=>10,'qr_secret'=>'private-profile-scan-token']);
        $customer->transactions()->create(['staff_id'=>$staff->id,'transaction_type'=>'stamp_added','quantity'=>1,'previous_balance'=>9,'new_balance'=>10,'reason'=>null,'idempotency_key'=>(string)\Illuminate\Support\Str::uuid(),'cycle_number'=>1]);
        $customer->redemptions()->create(['staff_id'=>$staff->id,'cycle_number'=>1,'reward_name'=>'Free Upsize','redeemed_at'=>now()]);
        $this->get('/admin/activity')->assertRedirect('/admin/login');
        $response=$this->actingAs($staff)->get("/admin/customers/{$customer->id}")->assertOk()
            ->assertSee('Back to customers')->assertSee('CUSTOMER QR CODE')->assertSee('ORN-0003')
            ->assertSee('Free Upsize')->assertSee('Redeemed')->assertSee('Free Coffee')->assertSee('Eligible')
            ->assertSee('Stamp Added')->assertSee('9 to 10')->assertSee('No reason provided')
            ->assertDontSee('Scan token')->assertDontSee('Ãƒ')->assertDontSee('â†’');
        $this->assertStringNotContainsString('<code>private-profile-scan-token</code>', $response->getContent());
        $this->assertStringContainsString('private-profile-scan-token', $response->getContent(), 'The existing customer QR still needs its token payload.');
        $this->actingAs($staff)->get('/admin/activity')->assertOk()->assertSee('Reward redemptions');
    }

    public function test_customer_profile_shows_an_empty_history_only_when_no_activity_exists(): void
    {
        $staff=\App\Models\User::factory()->create(['role'=>'admin']);
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-EMPTY1','full_name'=>'Empty Profile']);
        $this->actingAs($staff)->get("/admin/customers/{$customer->id}")->assertOk()
            ->assertSee('No stamp transactions or reward redemptions have been recorded.');

        $customer->redemptions()->create(['staff_id'=>$staff->id,'cycle_number'=>1,'reward_name'=>'Free Upsize','redeemed_at'=>now()]);
        $this->get("/admin/customers/{$customer->id}")->assertOk()
            ->assertSee('Free Upsize redeemed')
            ->assertDontSee('No stamp transactions or reward redemptions have been recorded.');
    }

    public function test_dashboard_reward_status_checks_the_current_stamp_cycle(): void
    {
        $staff=\App\Models\User::factory()->create(['role'=>'admin']);
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-0004','full_name'=>'Dashboard Customer','active_stamps'=>6]);
        $customer->redemptions()->create(['staff_id'=>$staff->id,'cycle_number'=>1,'reward_name'=>'Free Upsize','redeemed_at'=>now()]);
        $this->actingAs($staff)->get('/admin/dashboard')->assertOk()->assertSee('Upsize redeemed');
    }

    public function test_settings_are_admin_only_and_staff_creation_remains_unavailable(): void
    {
        $staff=\App\Models\User::factory()->create(['role'=>'staff']);
        $this->actingAs($staff)->get('/admin/settings')->assertForbidden();
        $this->actingAs($staff)->post('/admin/settings/staff',[])->assertNotFound();
        $this->actingAs(\App\Models\User::factory()->create(['role'=>'admin']))->get('/admin/settings')->assertOk()->assertDontSee('Create staff access');
    }

    public function test_staff_can_use_scanner_but_cannot_access_admin_customer_pages(): void
    {
        $staff = \App\Models\User::factory()->create(['role' => 'staff']);
        $qr = 'staff-authorized-qr-token';
        $customer = \App\Models\Customer::create([
            'customer_code' => 'ORN-AUTH01', 'full_name' => 'Role Boundary',
            'qr_secret' => $qr, 'qr_token_hash' => hash('sha256', $qr),
        ]);
        $this->actingAs($staff);

        $this->get('/admin/scanner')->assertOk();
        $this->getJson('/admin/scan/'.$qr)->assertOk();
        $this->get('/admin/dashboard')->assertForbidden();
        $this->get('/admin/customers')->assertForbidden();
        $this->get('/admin/customers/'.$customer->id)->assertForbidden();
        $this->get('/admin/activity')->assertForbidden();
        $this->get('/admin/settings')->assertForbidden();
        $this->get('/admin/notifications/failed')->assertForbidden();
    }

    public function test_unauthenticated_staff_operations_and_admin_posts_are_blocked(): void
    {
        $customer = \App\Models\Customer::create(['customer_code' => 'ORN-AUTH02', 'full_name' => 'Anonymous Access']);
        $this->postJson('/admin/customers/'.$customer->id.'/stamp/pending')->assertUnauthorized();
        $this->postJson('/admin/customers/'.$customer->id.'/stamp/confirm', ['confirmation_token' => (string) \Illuminate\Support\Str::uuid()])->assertUnauthorized();
        $this->postJson('/admin/customers/'.$customer->id.'/stamp/cancel')->assertUnauthorized();
        $this->postJson('/admin/customers/'.$customer->id.'/stamp', ['action' => 'void', 'idempotency_key' => (string) \Illuminate\Support\Str::uuid()])->assertUnauthorized();
        $this->postJson('/admin/customers/'.$customer->id.'/redeem', ['reward' => 'Free Upsize'])->assertUnauthorized();
        $this->post('/admin/notifications/1/retry')->assertRedirect(route('login'));
        $this->post('/admin/notifications/1/resume')->assertRedirect(route('login'));
        $this->assertSame(0, $customer->fresh()->active_stamps);
        $this->assertDatabaseCount('stamp_transactions', 0);
    }

    public function test_security_headers_and_csp_nonce_are_present_without_inline_script_exceptions(): void
    {
        $response = $this->get('/join')->assertOk();
        $csp = $response->headers->get('Content-Security-Policy');

        $this->assertNotNull($csp);
        $this->assertStringContainsString("script-src 'self' 'nonce-", $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertStringContainsString("camera=(self)", $response->headers->get('Permissions-Policy'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        $this->assertStringNotContainsString("script-src 'self' 'unsafe-inline'", $csp);
        $this->assertStringContainsString('nonce=', $response->getContent());
    }

    public function test_runtime_cookie_configuration_supports_secure_httponly_lax_sessions(): void
    {
        config(['session.secure' => true, 'session.http_only' => true, 'session.same_site' => 'lax']);
        $response = $this->get('/admin/login')->assertOk();
        $cookies = implode("\n", $response->headers->all('Set-Cookie'));

        $this->assertStringContainsString('secure', strtolower($cookies));
        $this->assertStringContainsString('httponly', strtolower($cookies));
        $this->assertStringContainsString('samesite=lax', strtolower($cookies));

        $blueprint = file_get_contents(base_path('render.yaml'));
        $this->assertStringContainsString("- key: SESSION_SECURE_COOKIE\n        value: \"true\"", $blueprint);
        $this->assertStringContainsString("- key: APP_KEY\n        sync: false", $blueprint);
        $this->assertStringNotContainsString('generateValue: true', $blueprint);
    }

    public function test_login_route_is_rate_limited(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post('/admin/login', ['email' => 'unknown@example.com', 'password' => 'invalid-password'])
                ->assertSessionHasErrors('email');
        }

        $this->post('/admin/login', ['email' => 'unknown@example.com', 'password' => 'invalid-password'])
            ->assertTooManyRequests();
    }

    public function test_production_hsts_is_added_only_to_secure_requests(): void
    {
        config(['app.env' => 'production']);
        $middleware = new \App\Http\Middleware\SecurityHeaders();
        $secure = $middleware->handle(\Illuminate\Http\Request::create('https://orion.example/'), fn () => new \Illuminate\Http\Response('ok'));
        $insecure = $middleware->handle(\Illuminate\Http\Request::create('http://orion.example/'), fn () => new \Illuminate\Http\Response('ok'));

        $this->assertSame('max-age=31536000', $secure->headers->get('Strict-Transport-Security'));
        $this->assertNull($insecure->headers->get('Strict-Transport-Security'));
        $this->assertStringContainsString('upgrade-insecure-requests', $secure->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('upgrade-insecure-requests', $insecure->headers->get('Content-Security-Policy'));
    }

    public function test_admin_and_staff_stamp_actions_always_apply_one_stamp_and_record_quantity(): void
    {
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-0010','full_name'=>'Bulk Stamp Customer']);
        $admin=\App\Models\User::factory()->create(['role'=>'admin']);
        $this->actingAs($admin);
        $this->confirmStamp($customer->id)->assertOk()->assertJsonPath('customer.stamps',1)->assertJsonPath('message','Stamp Added: 1/10');
        $this->assertDatabaseHas('stamp_transactions',['customer_id'=>$customer->id,'transaction_type'=>'stamp_added','quantity'=>1,'previous_balance'=>0,'new_balance'=>1]);
        $customer2=\App\Models\Customer::create(['customer_code'=>'ORN-0011','full_name'=>'Staff Stamp Customer']);
        $staff=\App\Models\User::factory()->create(['role'=>'staff']);
        $this->actingAs($staff);
        $this->confirmStamp($customer2->id)->assertOk()->assertJsonPath('customer.stamps',1);
    }

    public function test_repeated_stamp_submission_with_same_idempotency_key_creates_one_transaction(): void
    {
        $staff=\App\Models\User::factory()->create();
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-0012','full_name'=>'Idempotent Customer']);
        $this->actingAs($staff);
        $pending=$this->postJson('/admin/customers/'.$customer->id.'/stamp/pending')->assertOk();
        $payload=['confirmation_token'=>$pending->json('confirmation_token')];
        $this->postJson('/admin/customers/'.$customer->id.'/stamp/confirm',$payload)->assertOk();
        $this->postJson('/admin/customers/'.$customer->id.'/stamp/confirm',$payload)->assertStatus(409);
        $this->assertSame(1,$customer->fresh()->active_stamps);
        $this->assertDatabaseCount('stamp_transactions',1);
    }

    public function test_reward_catalog_contains_the_existing_upsizing_and_coffee_rules(): void
    {
        $this->assertDatabaseHas('rewards',['name'=>'Free Upsize','stamps_required'=>5,'resets_cycle'=>false,'is_active'=>true]);
        $this->assertDatabaseHas('rewards',['name'=>'Free Coffee','stamps_required'=>10,'resets_cycle'=>true,'is_active'=>true]);
        $this->assertSame(2,\App\Models\Reward::count());
    }

    public function test_stamp_notifications_send_for_additions_only_and_unlock_each_reward_once_per_cycle(): void
    {
        Mail::fake();
        $staff=\App\Models\User::factory()->create();
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-EMAIL1','full_name'=>'Stamp Email','first_name'=>'Stamp','email'=>'stamp@example.com','active_stamps'=>4]);
        $customer->cycles()->create(['cycle_number'=>1,'active_stamp_count'=>4,'started_at'=>now(),'status'=>'active']);
        $this->actingAs($staff);
        $this->confirmStamp($customer->id)->assertOk();
        Mail::assertQueued(CustomerLifecycleMail::class,fn($mail)=>$mail->notificationType==='stamp_updated'&&$mail->stampCount===5);
        Mail::assertQueued(CustomerLifecycleMail::class,fn($mail)=>$mail->notificationType==='reward_unlocked'&&$mail->rewardName==='Free Upsize');
        $this->assertSame(5,$customer->fresh()->active_stamps);
        Mail::assertQueued(CustomerLifecycleMail::class,2);
        $this->assertDatabaseCount('stamp_transactions',1);
        $this->actingAs($staff)->postJson('/admin/customers/'.$customer->id.'/stamp',['action'=>'void','idempotency_key'=>(string)\Illuminate\Support\Str::uuid()])->assertOk();
        Mail::assertQueued(CustomerLifecycleMail::class,2);
        $customer->update(['active_stamps'=>9]);
        $customer->cycles()->where('cycle_number',1)->update(['active_stamp_count'=>9]);
        $this->confirmStamp($customer->id)->assertOk();
        Mail::assertQueued(CustomerLifecycleMail::class,4);
        $this->assertSame(10,$customer->fresh()->active_stamps);
        Mail::assertQueued(CustomerLifecycleMail::class,fn($mail)=>$mail->notificationType==='stamp_updated'&&$mail->stampCount===10);
        Mail::assertQueued(CustomerLifecycleMail::class,fn($mail)=>$mail->notificationType==='reward_unlocked'&&$mail->rewardName==='Free Coffee');
        $this->assertDatabaseCount('customer_email_notifications',4);
    }

    public function test_failed_stamp_and_redemption_do_not_queue_mail_and_successful_redemptions_include_reward_name(): void
    {
        Mail::fake();
        $staff=\App\Models\User::factory()->create();
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-EMAIL2','full_name'=>'Reward Email','first_name'=>'Reward','email'=>'reward@example.com','active_stamps'=>10]);
        $this->actingAs($staff)->postJson('/admin/customers/'.$customer->id.'/stamp/pending')->assertUnprocessable();
        $this->postJson('/admin/customers/'.$customer->id.'/redeem',['reward'=>'Free Coffee'])->assertUnprocessable();
        Mail::assertNothingQueued();
        $this->postJson('/admin/customers/'.$customer->id.'/redeem',['reward'=>'Free Upsize'])->assertOk();
        Mail::assertQueued(CustomerLifecycleMail::class,fn($mail)=>$mail->notificationType==='reward_redeemed'&&$mail->rewardName==='Free Upsize');
        $this->postJson('/admin/customers/'.$customer->id.'/redeem',['reward'=>'Free Coffee'])->assertOk();
        Mail::assertQueued(CustomerLifecycleMail::class,2);
        Mail::assertQueued(CustomerLifecycleMail::class,fn($mail)=>$mail->notificationType==='reward_redeemed'&&$mail->rewardName==='Free Coffee');
    }

    public function test_queued_lifecycle_mails_require_database_commit_and_keep_both_email_templates(): void
    {
        $mail=new CustomerLifecycleMail('welcome','Ava');
        $this->assertInstanceOf(\Illuminate\Contracts\Queue\ShouldQueueAfterCommit::class,$mail);
        $this->assertSame('emails.customer-lifecycle',$mail->content()->view);
        $this->assertSame('emails.customer-lifecycle-text',$mail->content()->text);
    }

    public function test_email_notification_is_removed_and_not_queued_when_its_database_transaction_rolls_back(): void
    {
        config(['queue.default'=>'database']);
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-EMAIL3','full_name'=>'Rollback Email','first_name'=>'Rollback','email'=>'rollback@example.com']);
        DB::beginTransaction();
        try {
            app(CustomerEmailNotifications::class)->queueOnce($customer,'welcome:rollback-test','welcome');
            $this->assertSame(0,DB::table('jobs')->count());
            DB::rollBack();
        } catch (\Throwable $exception) {
            if (DB::transactionLevel()>1) DB::rollBack();
            throw $exception;
        }
        $this->assertDatabaseMissing('customer_email_notifications',['event_key'=>'welcome:rollback-test']);
        $this->assertDatabaseCount('jobs',0);
    }

    public function test_sync_queue_does_not_call_mailjet_before_commit_and_rollback_cancels_delivery(): void
    {
        config([
            'queue.default'=>'sync',
            'mail.default'=>'mailjet',
            'mail.mailers.mailjet.api_key'=>'test-primary-key',
            'mail.mailers.mailjet.secret_key'=>'test-secret-key',
        ]);
        \Illuminate\Support\Facades\Mail::purge('mailjet');
        Http::fake(['https://api.mailjet.com/v3.1/send'=>Http::response(['Messages'=>[['Status'=>'success']]],200)]);
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-EMAIL4','full_name'=>'Sync Email','first_name'=>'Sync','email'=>'sync@example.com']);
        DB::beginTransaction();
        app(CustomerEmailNotifications::class)->queueOnce($customer,'welcome:sync-rollback-test','welcome');
        Http::assertNothingSent();
        DB::rollBack();
        Http::assertNothingSent();
        $this->assertDatabaseMissing('customer_email_notifications',['event_key'=>'welcome:sync-rollback-test']);
    }

    public function test_sync_queue_processes_a_queued_notification_only_after_commit(): void
    {
        config([
            'queue.default'=>'sync',
            'mail.mailers.mailjet.api_key'=>'test-primary-key',
            'mail.mailers.mailjet.secret_key'=>'test-secret-key',
        ]);
        \Illuminate\Support\Facades\Mail::purge('mailjet');
        Http::fake(['https://api.mailjet.com/v3.1/send'=>Http::response(['Messages'=>[['Status'=>'success']]],200)]);
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-COMMIT1','full_name'=>'Commit Customer','first_name'=>'Commit','email'=>'commit@example.com']);
        $eventId=DB::table('customer_email_notifications')->insertGetId([
            'customer_id'=>$customer->id,'event_key'=>'welcome:'.$customer->id,'notification_type'=>'welcome',
            'delivery_status'=>'pending','attempt_count'=>0,'created_at'=>now(),'updated_at'=>now(),
        ]);
        $transactions=app('db.transactions');
        $transactions->begin('mailjet-sync-test',1);
        \Illuminate\Support\Facades\Mail::mailer('mailjet')->to($customer->email)->queue(new CustomerLifecycleMail('welcome','Commit',null,null,$eventId));
        Http::assertNothingSent();
        $this->assertDatabaseHas('customer_email_notifications',['id'=>$eventId,'delivery_status'=>'pending','attempt_count'=>0]);
        $transactions->commit('mailjet-sync-test',1,0);
        Http::assertSentCount(1);
        $this->assertDatabaseHas('customer_email_notifications',['id'=>$eventId,'delivery_status'=>'accepted','attempt_count'=>1]);
    }

    public function test_notification_delivery_tracking_defaults_old_rows_to_unknown_and_new_events_to_pending(): void
    {
        Mail::fake();
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-STATE01','full_name'=>'State Customer','first_name'=>'State','email'=>'state@example.com']);

        $this->assertTrue(app(CustomerEmailNotifications::class)->queueOnce($customer,'welcome:'.$customer->id,'welcome'));
        $pendingId=(int)DB::table('customer_email_notifications')->where('event_key','welcome:'.$customer->id)->value('id');
        $unknownId=DB::table('customer_email_notifications')->insertGetId([
            'customer_id'=>$customer->id,'event_key'=>'legacy:'.$customer->id,'notification_type'=>'welcome',
            'created_at'=>now(),'updated_at'=>now(),
        ]);

        $this->assertDatabaseHas('customer_email_notifications',['id'=>$pendingId,'delivery_status'=>'pending','attempt_count'=>0,'accepted_at'=>null]);
        $this->assertDatabaseHas('customer_email_notifications',['id'=>$unknownId,'delivery_status'=>'unknown','attempt_count'=>0,'accepted_at'=>null]);
        Mail::assertQueued(CustomerLifecycleMail::class,1);
    }

    public function test_notification_retry_reuses_failed_event_and_never_retries_accepted_events(): void
    {
        config(['queue.default'=>'sync','mail.default'=>'mailjet','mail.mailers.mailjet.api_key'=>'test-primary-key','mail.mailers.mailjet.secret_key'=>'test-secret-key']);
        \Illuminate\Support\Facades\Mail::purge('mailjet');
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-RETRY01','full_name'=>'Retry Customer','first_name'=>'Retry','email'=>'retry@example.com']);
        $eventId=DB::table('customer_email_notifications')->insertGetId([
            'customer_id'=>$customer->id,'event_key'=>'welcome:'.$customer->id,'notification_type'=>'welcome',
            'delivery_status'=>'failed','attempt_count'=>1,'last_attempted_at'=>now(),'last_failure_category'=>'network_error',
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        Http::fake(['https://api.mailjet.com/v3.1/send'=>Http::response(['Messages'=>[['Status'=>'success']]],200)]);

        $this->assertSame('accepted',app(CustomerEmailNotifications::class)->retryFailed($eventId));
        $this->assertDatabaseCount('customer_email_notifications',1);
        $this->assertDatabaseHas('customer_email_notifications',['id'=>$eventId,'delivery_status'=>'accepted','attempt_count'=>2,'last_failure_category'=>null]);
        $this->assertNotNull(DB::table('customer_email_notifications')->where('id',$eventId)->value('accepted_at'));
        Http::assertSentCount(1);

        $this->assertSame('not_retryable',app(CustomerEmailNotifications::class)->retryFailed($eventId));
        Http::assertSentCount(1);
    }

    public function test_duplicate_event_key_is_preserved_and_does_not_dispatch_another_notification(): void
    {
        Mail::fake();
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-DUPE01','full_name'=>'Duplicate Customer','first_name'=>'Duplicate','email'=>'duplicate@example.com']);
        $notifications=app(CustomerEmailNotifications::class);

        $this->assertTrue($notifications->queueOnce($customer,'welcome:'.$customer->id,'welcome'));
        $this->assertFalse($notifications->queueOnce($customer,'welcome:'.$customer->id,'welcome'));

        $this->assertDatabaseCount('customer_email_notifications',1);
        Mail::assertQueued(CustomerLifecycleMail::class,1);
    }

    public function test_concurrent_retry_during_an_in_flight_attempt_is_rejected(): void
    {
        config(['queue.default'=>'sync','mail.default'=>'mailjet','mail.mailers.mailjet.api_key'=>'test-primary-key','mail.mailers.mailjet.secret_key'=>'test-secret-key']);
        \Illuminate\Support\Facades\Mail::purge('mailjet');
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-CONCUR1','full_name'=>'Concurrent Customer','first_name'=>'Concurrent','email'=>'concurrent@example.com']);
        $eventId=DB::table('customer_email_notifications')->insertGetId([
            'customer_id'=>$customer->id,'event_key'=>'welcome:'.$customer->id,'notification_type'=>'welcome',
            'delivery_status'=>'failed','attempt_count'=>1,'last_attempted_at'=>now(),'last_failure_category'=>'network_error',
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        $nestedRetryStatus=null;
        Http::fake(function () use ($eventId, &$nestedRetryStatus) {
            $nestedRetryStatus=app(CustomerEmailNotifications::class)->retryFailed($eventId);

            return Http::response(['Messages'=>[['Status'=>'success']]],200);
        });

        $this->assertSame('accepted',app(CustomerEmailNotifications::class)->retryFailed($eventId));
        $this->assertSame('not_retryable',$nestedRetryStatus);
        Http::assertSentCount(1);
        $this->assertDatabaseHas('customer_email_notifications',['id'=>$eventId,'delivery_status'=>'accepted','attempt_count'=>2]);
    }

    public function test_conditional_delivery_claim_with_zero_affected_rows_never_calls_sender(): void
    {
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-ZERO01','full_name'=>'Zero Claim','first_name'=>'Zero','email'=>'zero@example.com']);
        $eventId=DB::table('customer_email_notifications')->insertGetId([
            'customer_id'=>$customer->id,'event_key'=>'welcome:'.$customer->id,'notification_type'=>'welcome',
            'delivery_status'=>'pending','attempt_count'=>0,'created_at'=>now(),'updated_at'=>now(),
        ]);
        DB::statement("CREATE TRIGGER reject_notification_claim BEFORE UPDATE OF delivery_status ON customer_email_notifications WHEN OLD.id = {$eventId} AND NEW.delivery_status = 'sending' BEGIN SELECT RAISE(IGNORE); END");
        $sendCalls=0;

        $result=app(CustomerEmailNotifications::class)->deliver($eventId,function() use (&$sendCalls) {
            $sendCalls++;
            return null;
        });

        $this->assertNull($result);
        $this->assertSame(0,$sendCalls);
        $this->assertDatabaseHas('customer_email_notifications',['id'=>$eventId,'delivery_status'=>'pending','attempt_count'=>0]);
    }

    public function test_fifth_sending_attempt_blocks_any_further_retry_and_does_not_reset_count(): void
    {
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-LIMIT1','full_name'=>'Limit Customer','first_name'=>'Limit','email'=>'limit@example.com']);
        $eventId=DB::table('customer_email_notifications')->insertGetId([
            'customer_id'=>$customer->id,'event_key'=>'welcome:'.$customer->id,'notification_type'=>'welcome',
            'delivery_status'=>'pending','attempt_count'=>4,'last_attempted_at'=>now(),'last_failure_category'=>null,
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        Http::fake();

        $sendCalls=0;
        app(CustomerEmailNotifications::class)->deliver($eventId,function() use (&$sendCalls) {
            $sendCalls++;
            throw new \RuntimeException('Simulated send failure.');
        });

        $this->assertSame(1,$sendCalls);
        $this->assertDatabaseHas('customer_email_notifications',['id'=>$eventId,'delivery_status'=>'failed','attempt_count'=>5]);
        $this->assertSame('attempt_limit',app(CustomerEmailNotifications::class)->retryFailed($eventId));
        Http::assertNothingSent();
        $this->assertDatabaseHas('customer_email_notifications',['id'=>$eventId,'delivery_status'=>'failed','attempt_count'=>5,'last_failure_category'=>'attempt_limit_reached']);
    }

    public function test_stale_pending_event_is_visible_and_resumes_through_guarded_delivery(): void
    {
        config(['queue.default'=>'sync','mail.default'=>'mailjet','mail.mailers.mailjet.api_key'=>'test-primary-key','mail.mailers.mailjet.secret_key'=>'test-secret-key']);
        \Illuminate\Support\Facades\Mail::purge('mailjet');
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-PEND01','full_name'=>'Pending Customer','first_name'=>'Pending','email'=>'pending@example.com']);
        $old=now()->subMinutes(6);
        $eventId=DB::table('customer_email_notifications')->insertGetId([
            'customer_id'=>$customer->id,'event_key'=>'welcome:'.$customer->id,'notification_type'=>'welcome',
            'delivery_status'=>'pending','attempt_count'=>0,'created_at'=>$old,'updated_at'=>$old,
        ]);
        $admin=\App\Models\User::factory()->create(['role'=>'admin']);
        $this->actingAs($admin)->get('/admin/notifications/failed')->assertOk()
            ->assertSee('Stale pending notifications')->assertSee((string)$eventId);
        Http::fake(['https://api.mailjet.com/v3.1/send'=>Http::response(['Messages'=>[['Status'=>'success']]],200)]);

        $this->actingAs($admin)->post('/admin/notifications/'.$eventId.'/resume')->assertRedirect(route('notifications.failed'));
        Http::assertSentCount(1);
        $this->assertDatabaseHas('customer_email_notifications',['id'=>$eventId,'delivery_status'=>'accepted','attempt_count'=>1]);
    }

    public function test_stale_sending_is_visible_for_investigation_without_retry_action(): void
    {
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-SEND01','full_name'=>'Sending Customer','first_name'=>'Sending','email'=>'sending@example.com']);
        $old=now()->subMinutes(6);
        $eventId=DB::table('customer_email_notifications')->insertGetId([
            'customer_id'=>$customer->id,'event_key'=>'welcome:'.$customer->id,'notification_type'=>'welcome',
            'delivery_status'=>'sending','attempt_count'=>1,'last_attempted_at'=>$old,'created_at'=>$old,'updated_at'=>$old,
        ]);
        $admin=\App\Models\User::factory()->create(['role'=>'admin']);
        $response=$this->actingAs($admin)->get('/admin/notifications/failed')->assertOk()
            ->assertSee('Stale sending notifications — investigate only')
            ->assertSee('may already have been accepted by Mailjet')
            ->assertSee('Sending — investigate only')
            ->assertSee((string)$eventId);

        $this->assertStringNotContainsString('/notifications/'.$eventId.'/resume',$response->getContent());
        $this->assertStringNotContainsString('/notifications/'.$eventId.'/retry',$response->getContent());
    }

    public function test_admin_recovery_post_requires_authentication_and_admin_role(): void
    {
        $staff=\App\Models\User::factory()->create(['role'=>'staff']);
        $this->post('/admin/notifications/123/retry')->assertRedirect(route('login'));
        $this->actingAs($staff)->post('/admin/notifications/123/retry')->assertForbidden();
        $this->actingAs($staff)->post('/admin/notifications/123/resume')->assertForbidden();
    }

    public function test_success_flash_is_rendered_on_email_recovery_page(): void
    {
        $admin=\App\Models\User::factory()->create(['role'=>'admin']);
        $this->actingAs($admin)->withSession(['success'=>'Mailjet accepted the retry.'])->get('/admin/notifications/failed')
            ->assertOk()->assertSee('Mailjet accepted the retry.');
    }

    public function test_admin_receives_attempt_limit_message_and_no_retry_is_dispatched(): void
    {
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-LIMIT2','full_name'=>'Limit UI Customer','first_name'=>'Limit','email'=>'limit-ui@example.com']);
        $eventId=DB::table('customer_email_notifications')->insertGetId([
            'customer_id'=>$customer->id,'event_key'=>'welcome:'.$customer->id,'notification_type'=>'welcome',
            'delivery_status'=>'failed','attempt_count'=>5,'created_at'=>now(),'updated_at'=>now(),
        ]);
        $admin=\App\Models\User::factory()->create(['role'=>'admin']);

        $this->actingAs($admin)->post('/admin/notifications/'.$eventId.'/retry')
            ->assertRedirect(route('notifications.failed'))
            ->assertSessionHas('error','This event reached the maximum of 5 sending attempts and cannot be retried.');
    }

    public function test_failed_event_with_unavailable_mailable_is_marked_with_sanitized_failure(): void
    {
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-PREP01','full_name'=>'Prepare Customer','first_name'=>'Prepare','email'=>'prepare@example.com']);
        $eventId=DB::table('customer_email_notifications')->insertGetId([
            'customer_id'=>$customer->id,'event_key'=>'invalid-key','notification_type'=>'welcome',
            'delivery_status'=>'failed','attempt_count'=>1,'created_at'=>now(),'updated_at'=>now(),
        ]);

        $this->assertSame('failed',app(CustomerEmailNotifications::class)->retryFailed($eventId));
        $this->assertDatabaseHas('customer_email_notifications',['id'=>$eventId,'delivery_status'=>'failed','last_failure_category'=>'event_preparation_failed','attempt_count'=>1]);
    }

    public function test_independent_database_connection_cannot_claim_an_event_already_being_sent(): void
    {
        $originalDefault=DB::getDefaultConnection();
        $originalConfigDefault=config('database.default');
        $path=tempnam(sys_get_temp_dir(),'orion-notification-');
        $pdo=new \PDO('sqlite:'.$path);
        $pdo->exec('CREATE TABLE customer_email_notifications (id INTEGER PRIMARY KEY, event_key TEXT UNIQUE, notification_type TEXT, delivery_status TEXT, attempt_count INTEGER, last_attempted_at TEXT NULL, last_failure_category TEXT NULL, accepted_at TEXT NULL, created_at TEXT, updated_at TEXT)');
        $pdo->exec("INSERT INTO customer_email_notifications (id,event_key,notification_type,delivery_status,attempt_count,created_at,updated_at) VALUES (1,'welcome:1','welcome','pending',0,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)");
        $connection=['driver'=>'sqlite','database'=>$path,'prefix'=>'','foreign_key_constraints'=>true];
        config(['database.connections.notification_primary'=>$connection,'database.connections.notification_secondary'=>$connection]);
        DB::purge('notification_primary');
        DB::purge('notification_secondary');
        DB::setDefaultConnection('notification_primary');
        $secondarySendCalls=0;

        try {
            app(CustomerEmailNotifications::class)->deliver(1,function() use (&$secondarySendCalls) {
                DB::setDefaultConnection('notification_secondary');
                try {
                    app(CustomerEmailNotifications::class)->deliver(1,function() use (&$secondarySendCalls) {
                        $secondarySendCalls++;
                        return null;
                    });
                } finally {
                    DB::setDefaultConnection('notification_primary');
                }
                return null;
            });
            $this->assertSame(0,$secondarySendCalls);
            $this->assertSame('failed',DB::table('customer_email_notifications')->where('id',1)->value('delivery_status'));
        } finally {
            DB::setDefaultConnection($originalDefault);
            config(['database.default'=>$originalConfigDefault]);
            DB::purge('notification_primary');
            DB::purge('notification_secondary');
            unset($pdo);
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_missing_mailjet_credentials_fail_the_event_without_calling_the_api(): void
    {
        config(['mail.default'=>'mailjet','mail.mailers.mailjet.api_key'=>'','mail.mailers.mailjet.secret_key'=>'']);
        \Illuminate\Support\Facades\Mail::purge('mailjet');
        Http::fake();
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-NOKEY1','full_name'=>'No Key Customer','first_name'=>'No Key','email'=>'nokey@example.com']);
        $eventId=DB::table('customer_email_notifications')->insertGetId([
            'customer_id'=>$customer->id,'event_key'=>'welcome:'.$customer->id,'notification_type'=>'welcome',
            'delivery_status'=>'pending','attempt_count'=>0,'created_at'=>now(),'updated_at'=>now(),
        ]);

        \Illuminate\Support\Facades\Mail::mailer('mailjet')->to($customer->email)->send(new CustomerLifecycleMail('welcome','No Key',null,null,$eventId));

        Http::assertNothingSent();
        $this->assertDatabaseHas('customer_email_notifications',['id'=>$eventId,'delivery_status'=>'failed','attempt_count'=>1,'last_failure_category'=>'credentials_missing']);
    }

    public function test_mailjet_connection_failure_is_recorded_as_failed_after_bounded_attempts(): void
    {
        config(['mail.default'=>'mailjet','mail.mailers.mailjet.api_key'=>'test-primary-key','mail.mailers.mailjet.secret_key'=>'test-secret-key','mail.mailers.mailjet.timeout'=>1]);
        \Illuminate\Support\Facades\Mail::purge('mailjet');
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-NET001','full_name'=>'Network Customer','first_name'=>'Network','email'=>'network@example.com']);
        $eventId=DB::table('customer_email_notifications')->insertGetId([
            'customer_id'=>$customer->id,'event_key'=>'welcome:'.$customer->id,'notification_type'=>'welcome',
            'delivery_status'=>'pending','attempt_count'=>0,'created_at'=>now(),'updated_at'=>now(),
        ]);
        $networkAttempts=0;
        Http::fake(function () use (&$networkAttempts) {
            $networkAttempts++;

            throw new \Illuminate\Http\Client\ConnectionException('Simulated network failure.');
        });

        \Illuminate\Support\Facades\Mail::mailer('mailjet')->to($customer->email)->send(new CustomerLifecycleMail('welcome','Network',null,null,$eventId));

        $this->assertSame(3,$networkAttempts);
        $this->assertDatabaseHas('customer_email_notifications',['id'=>$eventId,'delivery_status'=>'failed','attempt_count'=>1,'last_failure_category'=>'network_error']);
    }

    public function test_mailjet_timeout_is_recorded_as_failed_after_bounded_attempts(): void
    {
        config(['mail.default'=>'mailjet','mail.mailers.mailjet.api_key'=>'test-primary-key','mail.mailers.mailjet.secret_key'=>'test-secret-key','mail.mailers.mailjet.timeout'=>1]);
        \Illuminate\Support\Facades\Mail::purge('mailjet');
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-TIME01','full_name'=>'Timeout Customer','first_name'=>'Timeout','email'=>'timeout@example.com']);
        $eventId=DB::table('customer_email_notifications')->insertGetId([
            'customer_id'=>$customer->id,'event_key'=>'welcome:'.$customer->id,'notification_type'=>'welcome',
            'delivery_status'=>'pending','attempt_count'=>0,'created_at'=>now(),'updated_at'=>now(),
        ]);
        $timeoutAttempts=0;
        Http::fake(function () use (&$timeoutAttempts) {
            $timeoutAttempts++;

            throw new \Illuminate\Http\Client\ConnectionException('Simulated timeout.');
        });

        \Illuminate\Support\Facades\Mail::mailer('mailjet')->to($customer->email)->send(new CustomerLifecycleMail('welcome','Timeout',null,null,$eventId));

        $this->assertSame(3,$timeoutAttempts);
        $this->assertDatabaseHas('customer_email_notifications',['id'=>$eventId,'delivery_status'=>'failed','attempt_count'=>1,'last_failure_category'=>'network_error']);
    }

    public function test_mailjet_retries_http_429_then_marks_the_event_accepted(): void
    {
        config(['mail.default'=>'mailjet','mail.mailers.mailjet.api_key'=>'test-primary-key','mail.mailers.mailjet.secret_key'=>'test-secret-key']);
        \Illuminate\Support\Facades\Mail::purge('mailjet');
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-RATE01','full_name'=>'Rate Customer','first_name'=>'Rate','email'=>'rate@example.com']);
        $eventId=DB::table('customer_email_notifications')->insertGetId([
            'customer_id'=>$customer->id,'event_key'=>'welcome:'.$customer->id,'notification_type'=>'welcome',
            'delivery_status'=>'pending','attempt_count'=>0,'created_at'=>now(),'updated_at'=>now(),
        ]);
        Http::fake(['https://api.mailjet.com/v3.1/send'=>Http::sequence()->pushStatus(429)->pushStatus(429)->push(['Messages'=>[['Status'=>'success']]],200)]);

        \Illuminate\Support\Facades\Mail::mailer('mailjet')->to($customer->email)->send(new CustomerLifecycleMail('welcome','Rate',null,null,$eventId));

        Http::assertSentCount(3);
        $this->assertDatabaseHas('customer_email_notifications',['id'=>$eventId,'delivery_status'=>'accepted','attempt_count'=>1]);
    }

    public function test_admin_only_email_recovery_does_not_show_recipient_details(): void
    {
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-ADMIN1','full_name'=>'Private Admin Test','first_name'=>'Private','email'=>'private@example.com']);
        DB::table('customer_email_notifications')->insert([
            'customer_id'=>$customer->id,'event_key'=>'welcome:'.$customer->id,'notification_type'=>'welcome',
            'delivery_status'=>'failed','attempt_count'=>1,'last_failure_category'=>'http_error','created_at'=>now(),'updated_at'=>now(),
        ]);
        $staff=\App\Models\User::factory()->create(['role'=>'staff']);
        $admin=\App\Models\User::factory()->create(['role'=>'admin']);

        $this->actingAs($staff)->get('/admin/notifications/failed')->assertForbidden();
        $this->actingAs($admin)->get('/admin/notifications/failed')->assertOk()
            ->assertSee('http error')->assertDontSee('ORN-ADMIN1')->assertDontSee('private@example.com')->assertDontSee('Private Admin Test');
    }

    public function test_registration_email_templates_render_html_and_plain_text_without_sending(): void
    {
        $mail=new CustomerLifecycleMail('reward_unlocked','Ava',null,'Free Upsize');
        $html=$mail->render();
        $content=$mail->content();
        $text=view($content->text,$content->with)->render();
        $this->assertStringContainsString('Free Upsize',$html);
        $this->assertStringContainsString('Hi Ava,',$text);
        $this->assertStringContainsString('ORION CAFE SPOT',$text);
    }

    public function test_mailjet_api_transport_sends_all_four_notification_templates_over_https(): void
    {
        config(['mail.mailers.mailjet.api_key'=>'test-primary-key','mail.mailers.mailjet.secret_key'=>'test-secret-key','mail.mailers.mailjet.timeout'=>5]);
        Http::fake(['https://api.mailjet.com/v3.1/send'=>Http::response(['Messages'=>[['Status'=>'success','To'=>[['MessageUUID'=>'test-message-id']]]]],200)]);

        foreach ([
            ['welcome','Ava',null,null,'Welcome to ORION CAFE SPOT'],
            ['stamp_updated','Ava',5,null,'Your ORION loyalty card was updated'],
            ['reward_unlocked','Ava',null,'Free Upsize','You unlocked a reward at ORION CAFE SPOT'],
            ['reward_redeemed','Ava',null,'Free Coffee','Your ORION CAFE SPOT reward was redeemed'],
        ] as [$type,$name,$count,$reward,$subject]) {
            \Illuminate\Support\Facades\Mail::mailer('mailjet')->to('customer@example.com')->send(new CustomerLifecycleMail($type,$name,$count,$reward));
        }

        Http::assertSentCount(4);
        Http::assertSent(fn($request)=>$request->url()==='https://api.mailjet.com/v3.1/send'
            &&$request->method()==='POST'
            &&$request->hasHeader('Authorization','Basic '.base64_encode('test-primary-key:test-secret-key'))
            &&$request['Messages'][0]['To'][0]['Email']==='customer@example.com'
            &&isset($request['Messages'][0]['HTMLPart'],$request['Messages'][0]['TextPart']));
    }

    public function test_welcome_processing_and_mailjet_acceptance_logs_share_only_the_notification_event_id(): void
    {
        config([
            'app.env'=>'production',
            'queue.default'=>'sync',
            'mail.default'=>'mailjet',
            'mail.mailers.mailjet.api_key'=>'test-primary-key',
            'mail.mailers.mailjet.secret_key'=>'test-secret-key',
        ]);
        \Illuminate\Support\Facades\Mail::purge('mailjet');
        Http::fake(['https://api.mailjet.com/v3.1/send'=>Http::response(['Messages'=>[['Status'=>'success']]],200)]);
        \Illuminate\Support\Facades\Log::spy();

        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-LOG001','full_name'=>'Log Test','first_name'=>'Log','email'=>'customer@example.com']);
        $eventId=DB::table('customer_email_notifications')->insertGetId([
            'customer_id'=>$customer->id,'event_key'=>'welcome:'.$customer->id,'notification_type'=>'welcome',
            'delivery_status'=>'pending','attempt_count'=>0,'created_at'=>now(),'updated_at'=>now(),
        ]);

        \Illuminate\Support\Facades\Mail::mailer('mailjet')->to($customer->email)->send(new CustomerLifecycleMail('welcome','Log',null,null,$eventId));

        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->with(
            'Customer lifecycle email processing started after transaction commit.',
            \Mockery::on(fn($context)=>$context['notification_event_id']===$eventId&&$context['notification_type']==='welcome'&&$context['mail_default']==='mailjet'&&$context['queue_default']==='sync'&&$context['transport_class']===\App\Mail\Transport\MailjetApiTransport::class),
        )->once();
        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->with('Mailjet HTTPS API request starting.',['notification_event_id'=>$eventId])->once();
        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->with('Mailjet HTTP response received.',['notification_event_id'=>$eventId,'http_status'=>200])->once();
        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->with('Mailjet API accepted the message.',['notification_event_id'=>$eventId,'http_status'=>200])->once();
        Http::assertSent(fn($request)=>$request['Messages'][0]['To'][0]['Email']===$customer->email
            &&! array_key_exists('X-Orion-Notification-Event-ID',$request['Messages'][0]));
        $this->assertDatabaseHas('customer_email_notifications',['id'=>$eventId,'delivery_status'=>'accepted','attempt_count'=>1]);
    }

    public function test_mailjet_api_transport_rejects_failed_http_and_api_responses(): void
    {
        config(['mail.mailers.mailjet.api_key'=>'test-primary-key','mail.mailers.mailjet.secret_key'=>'test-secret-key']);
        Http::fake(['https://api.mailjet.com/v3.1/send'=>Http::response(['ErrorMessage'=>'Unauthorized'],401)]);
        try {
            \Illuminate\Support\Facades\Mail::mailer('mailjet')->to('customer@example.com')->send(new CustomerLifecycleMail('welcome','Ava'));
            $this->fail('An HTTP authentication failure must fail mail delivery.');
        } catch (\Symfony\Component\Mailer\Exception\TransportException $exception) {
            $this->assertStringContainsString('HTTP 401',$exception->getMessage());
        }
    }

    public function test_mailjet_api_transport_rejects_mailjet_message_level_errors(): void
    {
        config(['mail.mailers.mailjet.api_key'=>'test-primary-key','mail.mailers.mailjet.secret_key'=>'test-secret-key']);
        Http::fake(['https://api.mailjet.com/v3.1/send'=>Http::response(['Messages'=>[['Status'=>'error']]],200)]);
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-REJECT1','full_name'=>'Reject Customer','first_name'=>'Reject','email'=>'reject@example.com']);
        $eventId=DB::table('customer_email_notifications')->insertGetId([
            'customer_id'=>$customer->id,'event_key'=>'welcome:'.$customer->id,'notification_type'=>'welcome',
            'delivery_status'=>'pending','attempt_count'=>0,'created_at'=>now(),'updated_at'=>now(),
        ]);

        \Illuminate\Support\Facades\Mail::mailer('mailjet')->to($customer->email)->send(new CustomerLifecycleMail('welcome','Reject',null,null,$eventId));

        $this->assertDatabaseHas('customer_email_notifications',['id'=>$eventId,'delivery_status'=>'failed','attempt_count'=>1,'last_failure_category'=>'api_rejected']);
    }

    public function test_mailjet_api_transport_retries_server_errors_then_fails_cleanly(): void
    {
        config(['mail.mailers.mailjet.api_key'=>'test-primary-key','mail.mailers.mailjet.secret_key'=>'test-secret-key']);
        Http::fake(['https://api.mailjet.com/v3.1/send'=>Http::sequence()->pushStatus(503)->pushStatus(503)->pushStatus(503)]);
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-SERVER1','full_name'=>'Server Customer','first_name'=>'Server','email'=>'server@example.com']);
        $eventId=DB::table('customer_email_notifications')->insertGetId([
            'customer_id'=>$customer->id,'event_key'=>'welcome:'.$customer->id,'notification_type'=>'welcome',
            'delivery_status'=>'pending','attempt_count'=>0,'created_at'=>now(),'updated_at'=>now(),
        ]);

        \Illuminate\Support\Facades\Mail::mailer('mailjet')->to($customer->email)->send(new CustomerLifecycleMail('welcome','Server',null,null,$eventId));

        Http::assertSentCount(3);
        $this->assertDatabaseHas('customer_email_notifications',['id'=>$eventId,'delivery_status'=>'failed','attempt_count'=>1,'last_failure_category'=>'http_error']);
    }

    public function test_production_sync_mail_failure_is_logged_without_turning_a_committed_action_into_an_http_failure(): void
    {
        config([
            'app.env'=>'production',
            'queue.default'=>'sync',
            'mail.mailers.mailjet.api_key'=>'test-primary-key',
            'mail.mailers.mailjet.secret_key'=>'test-secret-key',
        ]);
        \Illuminate\Support\Facades\Mail::purge('mailjet');
        Http::fake(['https://api.mailjet.com/v3.1/send'=>Http::response(['ErrorMessage'=>'Unauthorized'],401)]);
        \Illuminate\Support\Facades\Log::spy();

        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-FAIL01','full_name'=>'Failure Test','first_name'=>'Failure','email'=>'customer@example.com']);
        $eventId=DB::table('customer_email_notifications')->insertGetId([
            'customer_id'=>$customer->id,'event_key'=>'welcome:'.$customer->id,'notification_type'=>'welcome',
            'delivery_status'=>'pending','attempt_count'=>0,'created_at'=>now(),'updated_at'=>now(),
        ]);
        $mailable=(new CustomerLifecycleMail('welcome','Failure',null,null,$eventId))->to($customer->email);
        $result=$mailable->send(\Illuminate\Support\Facades\Mail::mailer('mailjet'));

        $this->assertNull($result);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->with(
            'Mailjet API request failed.',
            \Mockery::on(fn($context)=>$context['error_category']==='http_error'&&$context['http_status']===401),
        )->once();
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->with(
            'Customer lifecycle email processing failed.',
            \Mockery::on(fn($context)=>$context['notification_type']==='welcome'&&$context['error_category']==='http_error'&&$context['http_status']===401),
        )->once();
        $this->assertDatabaseHas('customer_email_notifications',['id'=>$eventId,'delivery_status'=>'failed','attempt_count'=>1,'last_failure_category'=>'http_error']);
    }

    public function test_customer_can_register_with_required_email_and_receive_private_card_access(): void
    {
        Mail::fake();
        $form=$this->get('/join')->assertOk()->assertSee('First name')->assertSee('Last name')->assertSee('Birthday')->assertSee('Email address');
        $response=$this->post('/join',['first_name'=>'Ava','last_name'=>'Santos','birthday'=>'2002-03-04','email'=>'Ava.Santos@example.com','registration_key'=>$form->viewData('formKey')]);
        $response->assertRedirect();
        $customer=\App\Models\Customer::where('customer_code','like','ORN-%')->firstOrFail();
        $eventId=DB::table('customer_email_notifications')->where('event_key','welcome:'.$customer->id)->value('id');
        Mail::assertQueued(CustomerLifecycleMail::class,fn($mail)=>$mail->notificationType==='welcome'&&$mail->firstName==='Ava'&&$mail->notificationEventId===(int)$eventId);
        $this->assertDatabaseHas('customer_email_notifications',['customer_id'=>$customer->id,'event_key'=>'welcome:'.$customer->id,'notification_type'=>'welcome']);
        $this->assertNotSame($customer->qr_token_hash,$customer->card_access_token_hash);
        $this->assertSame('ava.santos@example.com',$customer->email);
        $this->assertDatabaseHas('stamp_cycles',['customer_id'=>$customer->id,'cycle_number'=>1,'active_stamp_count'=>0]);
        $this->get($response->headers->get('Location'))->assertOk()->assertSee('Get your loyalty card');
        preg_match('~/welcome/([^/?]+)~',$response->headers->get('Location'),$matches);
        $card=$this->get('/card/'.$matches[1])->assertOk()->assertSee('Ava Santos')->assertSee('MEMBER ID')->assertSee('Your permanent personal loyalty QR code')->assertSee('CURRENT CARD')->assertSee('Free Upsize')->assertSee('Free Coffee')->assertSee('PLEASE SHOW THIS QR TO OUR TEAM AT THE COUNTER.');
        $card->assertSee('integrity="sha512-CNgIRecGo7nphbeZ04Sc13ka07paqdeTu0WR1IM4kNcpmBAUSHSQX0FslNhTDadL4O5SAGapGt4FodqL8My0mA=="', false);
        $this->assertNotNull($card->headers->get('Content-Security-Policy'));
        $this->assertSame(10,substr_count($card->getContent(),'class="stamp-dot'));
        $this->assertStringContainsString('no-store',$card->headers->get('Cache-Control'));
        $staff=\App\Models\User::factory()->create();
        $this->getJson('/admin/scan/'.$customer->qr_secret)->assertUnauthorized();
        $this->actingAs($staff)->getJson('/admin/scan/'.$customer->qr_secret)->assertOk()->assertJsonPath('code',$customer->customer_code);
        $this->confirmStamp($customer->id)->assertOk();
        $this->getJson('/card/'.$matches[1].'/status')->assertOk()->assertJsonPath('stamps',1)->assertJsonPath('upsize',false);
        $this->get('/card/not-a-valid-token')->assertNotFound();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $again=$this->get('/join');
        $duplicate=$this->from('/join')->post('/join',['first_name'=>' Ava ','last_name'=>'Santos','birthday'=>'2002-03-04','email'=>'AVA.SANTOS@example.com','registration_key'=>$again->viewData('formKey')]);
        $duplicate->assertRedirect('/join')->assertSessionHasErrors('email');
        $this->assertDatabaseCount('customers',1);
    }

    public function test_customer_registration_requires_valid_email_and_all_required_fields(): void
    {
        $form=$this->get('/join');
        $this->from('/join')->post('/join',['first_name'=>'Ava','last_name'=>'Santos','birthday'=>'2002-03-04','email'=>'not-an-email','registration_key'=>$form->viewData('formKey')])->assertSessionHasErrors('email');
        $again=$this->get('/join');
        $this->from('/join')->post('/join',['first_name'=>'Ava','last_name'=>'Santos','birthday'=>'2002-03-04','registration_key'=>$again->viewData('formKey')])->assertSessionHasErrors('email');
        $this->assertDatabaseCount('customers',0);
    }

    public function test_customers_may_share_names_and_birthdays_but_need_distinct_emails(): void
    {
        $payload=['first_name'=>'Ava','last_name'=>'Santos','birthday'=>'2002-03-04'];
        $firstForm=$this->get('/join');
        $this->post('/join',[...$payload,'email'=>'ava1@example.com','registration_key'=>$firstForm->viewData('formKey')])->assertRedirect();
        $secondForm=$this->get('/join');
        $this->post('/join',[...$payload,'email'=>'ava2@example.com','registration_key'=>$secondForm->viewData('formKey')])->assertRedirect();
        $this->assertDatabaseCount('customers',2);
        $this->assertDatabaseCount('stamp_cycles',2);
    }

    public function test_existing_customers_without_email_remain_valid_and_case_insensitive_email_uniqueness_is_enforced(): void
    {
        $existing=\App\Models\Customer::create(['customer_code'=>'ORN-0098','full_name'=>'Existing Customer','email'=>null]);
        \App\Models\Customer::create(['customer_code'=>'ORN-0099','full_name'=>'Another Existing Customer','email'=>null]);
        $this->assertDatabaseHas('customers',['id'=>$existing->id,'email'=>null]);
        $form=$this->get('/join');
        $this->post('/join',['first_name'=>'Email','last_name'=>'Owner','birthday'=>'2000-01-01','email'=>'existing@example.com','registration_key'=>$form->viewData('formKey')])->assertRedirect();
        $this->assertDatabaseHas('customers',['email'=>'existing@example.com']);
        $duplicateForm=$this->get('/join');
        $this->from('/join')->post('/join',['first_name'=>'Other','last_name'=>'Person','birthday'=>'2001-01-01','email'=>' EXISTING@example.com ','registration_key'=>$duplicateForm->viewData('formKey')])->assertSessionHasErrors('email');
        try {
            \App\Models\Customer::create(['customer_code'=>'ORN-0100','full_name'=>'Direct Duplicate','email'=>'EXISTING@example.com']);
            $this->fail('The database email unique index should reject a case-insensitive duplicate.');
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->assertTrue(true);
        }
        $this->assertDatabaseCount('customers',3);
    }

    public function test_feedback_is_validated_and_saved_without_contact_details(): void
    {
        $this->from('/feedback')->post('/feedback',['category'=>'Coffee','rating'=>5,'message'=>'Great coffee and service.'])->assertRedirect('/feedback');
        $this->assertDatabaseHas('feedback',['customer_id'=>null,'category'=>'Coffee','rating'=>5,'message'=>'Great coffee and service.']);
        $this->from('/feedback')->post('/feedback',['category'=>'Coffee','rating'=>9,'message'=>'Hi'])->assertSessionHasErrors(['rating','message']);
    }

    public function test_wifi_page_explains_that_browser_cannot_claim_connection(): void
    {
        config(['services.orion_wifi.ssid'=>'OrionGuest','services.orion_wifi.password'=>'sample-password']);
        $this->get('/wifi')->assertOk()->assertSee('OrionGuest')->assertSee('cannot join it automatically')->assertSee('sample-password');
    }

    public function test_admin_scanner_is_qr_only_and_has_camera_retry_and_controls(): void
    {
        $staff=\App\Models\User::factory()->create();
        $this->actingAs($staff)->get('/admin/scanner')->assertOk()->assertSee('Stop scanner')->assertSee('Retry camera')->assertDontSee('Dashboard')->assertDontSee('Customers')->assertDontSee('Stamp activity')->assertDontSee('Settings')->assertDontSee('Email recovery')->assertDontSee('Find a customer')->assertDontSee('Name or ORN-0001')->assertDontSee('Reason for voiding')->assertDontSee('Add drinks')->assertSee('ADD STAMP (+)')->assertSee('VOID STAMP (-)');
        $this->assertStringContainsString("'Start scanner'", file_get_contents(public_path('js/scanner.js')));
        $scannerResponse = $this->withServerVariables(['HTTP_X_FORWARDED_PROTO'=>'https', 'HTTP_X_FORWARDED_HOST'=>'attacker.example'])->actingAs($staff)->get('/admin/scanner')->assertOk()
            ->assertSee('https://localhost/admin/scan')
            ->assertSee('integrity="sha512-r6rDA7W6ZeQhvl8S7yRVQUKVHdexq+GAlNkNNqVC7YyIV+NwqCTJe2hDWCiffTyRNOeGEzRRJ9ifvRm/HCzGYg=="', false);
        $this->assertStringNotContainsString('attacker.example', $scannerResponse->getContent(), 'Untrusted forwarded host must not change generated URLs.');
    }
}
