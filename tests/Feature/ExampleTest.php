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
        $staff=\App\Models\User::factory()->create();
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

    public function test_stamp_notifications_send_for_additions_only_and_unlock_each_reward_once_per_cycle(): void
    {
        Mail::fake();
        $staff=\App\Models\User::factory()->create();
        $customer=\App\Models\Customer::create(['customer_code'=>'ORN-EMAIL1','full_name'=>'Stamp Email','first_name'=>'Stamp','email'=>'stamp@example.com','active_stamps'=>4]);
        $customer->cycles()->create(['cycle_number'=>1,'active_stamp_count'=>4,'started_at'=>now(),'status'=>'active']);
        $addKey=(string)\Illuminate\Support\Str::uuid();
        $this->actingAs($staff)->postJson('/admin/customers/'.$customer->id.'/stamp',['action'=>'add','idempotency_key'=>$addKey])->assertOk();
        Mail::assertQueued(CustomerLifecycleMail::class,fn($mail)=>$mail->notificationType==='stamp_updated'&&$mail->stampCount===5);
        Mail::assertQueued(CustomerLifecycleMail::class,fn($mail)=>$mail->notificationType==='reward_unlocked'&&$mail->rewardName==='Free Upsize');
        $this->assertSame(5,$customer->fresh()->active_stamps);
        $this->actingAs($staff)->postJson('/admin/customers/'.$customer->id.'/stamp',['action'=>'add','idempotency_key'=>$addKey])->assertOk();
        Mail::assertQueued(CustomerLifecycleMail::class,2);
        $this->assertDatabaseCount('stamp_transactions',1);
        $this->actingAs($staff)->postJson('/admin/customers/'.$customer->id.'/stamp',['action'=>'void','idempotency_key'=>(string)\Illuminate\Support\Str::uuid()])->assertOk();
        Mail::assertQueued(CustomerLifecycleMail::class,2);
        $customer->update(['active_stamps'=>9]);
        $customer->cycles()->where('cycle_number',1)->update(['active_stamp_count'=>9]);
        $this->actingAs($staff)->postJson('/admin/customers/'.$customer->id.'/stamp',['action'=>'add','idempotency_key'=>(string)\Illuminate\Support\Str::uuid()])->assertOk();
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
        $this->actingAs($staff)->postJson('/admin/customers/'.$customer->id.'/stamp',['action'=>'add','idempotency_key'=>(string)\Illuminate\Support\Str::uuid()])->assertUnprocessable();
        $this->postJson('/admin/customers/'.$customer->id.'/redeem',['reward'=>'Free Coffee'])->assertUnprocessable();
        Mail::assertNothingQueued();
        $this->postJson('/admin/customers/'.$customer->id.'/redeem',['reward'=>'Free Upsize'])->assertOk();
        Mail::assertQueued(CustomerLifecycleMail::class,fn($mail)=>$mail->notificationType==='reward_redeemed'&&$mail->rewardName==='Free Upsize');
        $this->postJson('/admin/customers/'.$customer->id.'/redeem',['reward'=>'Free Coffee'])->assertOk();
        Mail::assertQueued(CustomerLifecycleMail::class,2);
        Mail::assertQueued(CustomerLifecycleMail::class,fn($mail)=>$mail->notificationType==='reward_redeemed'&&$mail->rewardName==='Free Coffee');
    }

    public function test_queued_lifecycle_mails_require_database_commit_and_retry_safely(): void
    {
        $mail=new CustomerLifecycleMail('welcome','Ava');
        $this->assertInstanceOf(\Illuminate\Contracts\Queue\ShouldQueueAfterCommit::class,$mail);
        $this->assertSame(3,$mail->tries);
        $this->assertSame([30,120,300],$mail->backoff);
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
        $transactions=app('db.transactions');
        $transactions->begin('mailjet-sync-test',1);
        \Illuminate\Support\Facades\Mail::mailer('mailjet')->to('customer@example.com')->queue(new CustomerLifecycleMail('welcome','Ava'));
        Http::assertNothingSent();
        $transactions->commit('mailjet-sync-test',1,0);
        Http::assertSentCount(1);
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

        \Illuminate\Support\Facades\Mail::mailer('mailjet')->to('customer@example.com')->send(new CustomerLifecycleMail('welcome','Ava',null,null,73));

        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->with(
            'Customer lifecycle email processing started after transaction commit.',
            \Mockery::on(fn($context)=>$context['notification_event_id']===73&&$context['notification_type']==='welcome'&&$context['mail_default']==='mailjet'&&$context['queue_default']==='sync'&&$context['transport_class']===\App\Mail\Transport\MailjetApiTransport::class),
        )->once();
        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->with('Mailjet HTTPS API request starting.',['notification_event_id'=>73])->once();
        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->with('Mailjet HTTP response received.',['notification_event_id'=>73,'http_status'=>200])->once();
        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->with('Mailjet API accepted the message.',['notification_event_id'=>73,'http_status'=>200])->once();
        Http::assertSent(fn($request)=>$request['Messages'][0]['To'][0]['Email']==='customer@example.com'
            &&! array_key_exists('X-Orion-Notification-Event-ID',$request['Messages'][0]));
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
        try {
            \Illuminate\Support\Facades\Mail::mailer('mailjet')->to('customer@example.com')->send(new CustomerLifecycleMail('welcome','Ava'));
            $this->fail('A Mailjet API error status must fail mail delivery.');
        } catch (\Symfony\Component\Mailer\Exception\TransportException $exception) {
            $this->assertStringContainsString('did not accept',$exception->getMessage());
        }
    }

    public function test_mailjet_api_transport_retries_server_errors_then_fails_cleanly(): void
    {
        config(['mail.mailers.mailjet.api_key'=>'test-primary-key','mail.mailers.mailjet.secret_key'=>'test-secret-key']);
        Http::fake(['https://api.mailjet.com/v3.1/send'=>Http::sequence()->pushStatus(503)->pushStatus(503)->pushStatus(503)]);
        try {
            \Illuminate\Support\Facades\Mail::mailer('mailjet')->to('customer@example.com')->send(new CustomerLifecycleMail('welcome','Ava'));
            $this->fail('Repeated server failures must fail mail delivery.');
        } catch (\Symfony\Component\Mailer\Exception\TransportException $exception) {
            $this->assertStringContainsString('HTTP 503',$exception->getMessage());
        }
        Http::assertSentCount(3);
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

        $mailable=(new CustomerLifecycleMail('welcome','Ava'))->to('customer@example.com');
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
        $this->actingAs($staff)->get('/admin/scanner')->assertOk()->assertSee('Stop scanner')->assertSee('Retry camera')->assertDontSee('Find a customer')->assertDontSee('Name or ORN-0001')->assertDontSee('Reason for voiding')->assertDontSee('Add drinks')->assertSee('ADD STAMP (+)')->assertSee('VOID STAMP (-)');
        $this->assertStringContainsString("'Start scanner'", file_get_contents(public_path('js/scanner.js')));
        $this->withServerVariables(['HTTP_X_FORWARDED_PROTO'=>'https'])->actingAs($staff)->get('/admin/scanner')->assertSee('https://localhost/admin/scan');
    }
}
