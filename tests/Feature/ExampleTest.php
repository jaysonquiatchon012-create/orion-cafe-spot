<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;
    /**
     * A basic test example.
     */
    public function test_visitors_are_sent_to_the_staff_login(): void
    {
        $response = $this->get('/');

        $response->assertOk()->assertSee('Start earning rewards');
    }

    public function test_staff_can_open_the_dashboard_but_visitors_cannot(): void
    {
        $this->get('/admin/dashboard')->assertRedirect('/admin/login');
        $this->actingAs(\App\Models\User::factory()->create())->get('/admin/dashboard')->assertOk();
    }

    public function test_stamp_changes_are_recorded_and_enforce_the_ten_stamp_limit(): void
    {
        $staff=\App\Models\User::factory()->create();
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-0001','full_name'=>'Test Customer']);
        $this->actingAs($staff)->postJson("/admin/customers/{$customer->id}/stamp",['action'=>'add','idempotency_key'=>(string)\Illuminate\Support\Str::uuid()])->assertOk();
        $cycle=\App\Models\StampCycle::where('customer_id',$customer->id)->where('cycle_number',1)->firstOrFail();
        $this->assertDatabaseHas('stamp_transactions',['customer_id'=>$customer->id,'stamp_cycle_id'=>$cycle->id,'quantity'=>1,'new_balance'=>1]);
        $this->assertDatabaseHas('stamp_cycles',['customer_id'=>$customer->id,'cycle_number'=>1,'active_stamp_count'=>1]);
        $customer->update(['active_stamps'=>10]);
        $this->postJson("/admin/customers/{$customer->id}/stamp",['action'=>'add','idempotency_key'=>(string)\Illuminate\Support\Str::uuid()])->assertUnprocessable();
        $this->assertSame(10,$customer->fresh()->active_stamps);
    }

    public function test_staff_can_void_one_stamp_without_a_reason(): void
    {
        $staff=\App\Models\User::factory()->create();
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-0005','full_name'=>'Void Customer','active_stamps'=>2]);
        $this->actingAs($staff)->postJson('/admin/customers/'.$customer->id.'/stamp',['action'=>'void','idempotency_key'=>(string)\Illuminate\Support\Str::uuid()])->assertOk()->assertJsonPath('customer.stamps',1)->assertJsonPath('message','Stamp Voided: 1/10');
        $this->assertDatabaseHas('stamp_transactions',['customer_id'=>$customer->id,'transaction_type'=>'stamp_voided','quantity'=>1,'previous_balance'=>2,'new_balance'=>1,'reason'=>null]);
        $this->assertDatabaseHas('stamp_cycles',['customer_id'=>$customer->id,'cycle_number'=>1,'active_stamp_count'=>1]);
    }

    public function test_reward_cycle_keeps_rewards_and_resets_only_after_coffee_redemption(): void
    {
        $staff=\App\Models\User::factory()->create();
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-0002','full_name'=>'Reward Customer','active_stamps'=>10]);
        $token=$customer->qr_token;
        $this->actingAs($staff)->postJson("/admin/customers/{$customer->id}/redeem",['reward'=>'Free Coffee'])->assertUnprocessable();
        $this->postJson("/admin/customers/{$customer->id}/redeem",['reward'=>'Free Upsize'])->assertOk();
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

    public function test_customer_profile_and_activity_pages_render(): void
    {
        $staff=\App\Models\User::factory()->create();
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-0003','full_name'=>'Profile Customer']);
        $this->get('/admin/activity')->assertRedirect('/admin/login');
        $this->actingAs($staff)->get("/admin/customers/{$customer->id}")->assertOk()->assertSee('Scan token');
        $this->actingAs($staff)->get('/admin/activity')->assertOk()->assertSee('Reward redemptions');
    }

    public function test_dashboard_reward_status_checks_the_current_stamp_cycle(): void
    {
        $staff=\App\Models\User::factory()->create();
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-0004','full_name'=>'Dashboard Customer','active_stamps'=>6]);
        $customer->redemptions()->create(['staff_id'=>$staff->id,'cycle_number'=>1,'reward_name'=>'Free Upsize','redeemed_at'=>now()]);
        $this->actingAs($staff)->get('/admin/dashboard')->assertOk()->assertSee('Upsize redeemed');
    }

    public function test_staff_creation_has_been_removed_from_settings(): void
    {
        $staff=\App\Models\User::factory()->create(['role'=>'staff']);
        $this->actingAs($staff)->get('/admin/settings')->assertOk()->assertDontSee('Create staff access');
        $this->actingAs($staff)->post('/admin/settings/staff',[])->assertNotFound();
    }

    public function test_admin_and_staff_stamp_actions_always_apply_one_stamp_and_record_quantity(): void
    {
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-0010','full_name'=>'Bulk Stamp Customer']);
        $admin=\App\Models\User::factory()->create(['role'=>'admin']);
        $this->actingAs($admin)->postJson('/admin/customers/'.$customer->id.'/stamp',['action'=>'add','amount'=>8,'idempotency_key'=>(string)\Illuminate\Support\Str::uuid()])->assertOk()->assertJsonPath('customer.stamps',1)->assertJsonPath('message','Stamp Added: 1/10');
        $this->assertDatabaseHas('stamp_transactions',['customer_id'=>$customer->id,'transaction_type'=>'stamp_added','quantity'=>1,'previous_balance'=>0,'new_balance'=>1]);
        $customer2=\App\Models\Customer::create(['customer_code'=>'ORN-0011','full_name'=>'Staff Stamp Customer']);
        $staff=\App\Models\User::factory()->create(['role'=>'staff']);
        $this->actingAs($staff)->postJson('/admin/customers/'.$customer2->id.'/stamp',['action'=>'add','amount'=>8,'idempotency_key'=>(string)\Illuminate\Support\Str::uuid()])->assertOk()->assertJsonPath('customer.stamps',1);
    }

    public function test_repeated_stamp_submission_with_same_idempotency_key_creates_one_transaction(): void
    {
        $staff=\App\Models\User::factory()->create();
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-0012','full_name'=>'Idempotent Customer']);
        $key=(string)\Illuminate\Support\Str::uuid();
        $payload=['action'=>'add','idempotency_key'=>$key];
        $this->actingAs($staff)->postJson('/admin/customers/'.$customer->id.'/stamp',$payload)->assertOk();
        $this->postJson('/admin/customers/'.$customer->id.'/stamp',$payload)->assertOk();
        $this->assertSame(1,$customer->fresh()->active_stamps);
        $this->assertDatabaseCount('stamp_transactions',1);
    }

    public function test_reward_catalog_contains_the_existing_upsizing_and_coffee_rules(): void
    {
        $this->assertDatabaseHas('rewards',['name'=>'Free Upsize','stamps_required'=>5,'resets_cycle'=>false,'is_active'=>true]);
        $this->assertDatabaseHas('rewards',['name'=>'Free Coffee','stamps_required'=>10,'resets_cycle'=>true,'is_active'=>true]);
        $this->assertSame(2,\App\Models\Reward::count());
    }

    public function test_customer_can_register_with_only_name_and_birthday_and_receive_private_card_access(): void
    {
        $form=$this->get('/join')->assertOk()->assertSee('First name')->assertSee('Last name')->assertSee('Birthday');
        $response=$this->post('/join',['first_name'=>'Ava','last_name'=>'Santos','birthday'=>'2002-03-04','registration_key'=>$form->viewData('formKey')]);
        $response->assertRedirect();
        $customer=\App\Models\Customer::where('customer_code','like','ORN-%')->firstOrFail();
        $this->assertNotSame($customer->qr_token_hash,$customer->card_access_token_hash);
        $this->assertDatabaseHas('stamp_cycles',['customer_id'=>$customer->id,'cycle_number'=>1,'active_stamp_count'=>0]);
        $this->get($response->headers->get('Location'))->assertOk()->assertSee('Get your loyalty card');
        preg_match('~/welcome/([^/?]+)~',$response->headers->get('Location'),$matches);
        $card=$this->get('/card/'.$matches[1])->assertOk()->assertSee('Ava Santos')->assertSee('MEMBER ID')->assertSee('Your permanent personal loyalty QR code')->assertSee('CURRENT CARD')->assertSee('Free Upsize')->assertSee('Free Coffee')->assertSee('PLEASE SHOW THIS QR TO OUR TEAM AT THE COUNTER.');
        $this->assertSame(10,substr_count($card->getContent(),'class="stamp-dot'));
        $this->assertStringContainsString('no-store',$card->headers->get('Cache-Control'));
        $staff=\App\Models\User::factory()->create();
        $this->getJson('/admin/scan/'.$customer->qr_secret)->assertUnauthorized();
        $this->actingAs($staff)->getJson('/admin/scan/'.$customer->qr_secret)->assertOk()->assertJsonPath('code',$customer->customer_code);
        $this->postJson('/admin/customers/'.$customer->id.'/stamp',['action'=>'add','idempotency_key'=>(string)\Illuminate\Support\Str::uuid()])->assertOk();
        $this->getJson('/card/'.$matches[1].'/status')->assertOk()->assertJsonPath('stamps',1)->assertJsonPath('upsize',false);
        $this->get('/card/not-a-valid-token')->assertNotFound();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $again=$this->get('/join');
        $duplicate=$this->from('/join')->post('/join',['first_name'=>' Ava ','last_name'=>'Santos','birthday'=>'2002-03-04','registration_key'=>$again->viewData('formKey')]);
        $duplicate->assertRedirect('/join')->assertSessionHasErrors('duplicate');
        $this->assertDatabaseCount('customers',1);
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
        $this->actingAs($staff)->get('/admin/scanner')->assertOk()->assertSee('Stop scanner')->assertSee('Retry camera')->assertDontSee('Find a customer')->assertDontSee('Name or ORN-0001')->assertDontSee('Reason for voiding')->assertDontSee('Add drinks')->assertSee('ADD STAMP (+)')->assertSee('VOID STAMP (-)');
        $this->assertStringContainsString("'Start scanner'", file_get_contents(public_path('js/scanner.js')));
        $this->withServerVariables(['HTTP_X_FORWARDED_PROTO'=>'https'])->actingAs($staff)->get('/admin/scanner')->assertSee('https://localhost/admin/scan');
    }
}
