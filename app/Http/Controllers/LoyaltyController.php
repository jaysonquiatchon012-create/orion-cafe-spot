<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\StampTransaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Models\StampCycle;
use App\Services\GoogleWalletService;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use App\Services\CustomerEmailNotifications;

class LoyaltyController extends Controller
{
    public function loginForm() { return view('login'); }
    public function login(Request $request) {
        $data=$request->validate(['email'=>['required','email'],'password'=>['required','string']]);
        if(Auth::attempt($data) && Auth::user()->account_status==='active') {
            $request->session()->regenerate();
            if (Auth::user()->role === 'staff') {
                $request->session()->forget('url.intended');

                return redirect()->route('scanner');
            }

            return redirect()->intended(route('dashboard'));
        }
        Auth::logout(); return back()->withErrors(['email'=>'The email or password is incorrect, or this account is inactive.'])->onlyInput('email');
    }
    public function logout(Request $request) { Auth::logout(); $request->session()->invalidate(); $request->session()->regenerateToken(); return redirect()->route('login'); }
    public function dashboard(Request $request) {
        $q=trim($request->query('q',''));
        $customers=Customer::with('redemptions')->when($q,fn($b)=>$b->where(fn($x)=>$x->whereRaw('LOWER(full_name) LIKE ?', ['%'.strtolower($q).'%'])->orWhereRaw('LOWER(customer_code) LIKE ?', ['%'.strtolower($q).'%'])))->orderByDesc('active_stamps')->paginate(10)->withQueryString();
        return view('dashboard',['customers'=>$customers,'total'=>Customer::count(),'withStamps'=>Customer::where('account_status','active')->where('active_stamps','>',0)->count(),'stamps'=>Customer::where('account_status','active')->sum('active_stamps'),'recent'=>StampTransaction::with(['customer','staff'])->latest()->limit(5)->get()]);
    }
    public function customers(Request $request) {
        $q=trim($request->query('q','')); $customers=Customer::when($q,fn($b)=>$b->where(fn($x)=>$x->whereRaw('LOWER(full_name) LIKE ?', ['%'.strtolower($q).'%'])->orWhereRaw('LOWER(customer_code) LIKE ?', ['%'.strtolower($q).'%'])))->latest()->paginate(15)->withQueryString(); return view('customers',compact('customers','q'));
    }
    public function customer(Customer $customer)
    {
        $customer->load(['transactions.staff', 'redemptions.staff']);

        $transactions = $customer->transactions->map(fn ($transaction) => [
            'action' => Str::headline($transaction->transaction_type),
            'balance' => $transaction->previous_balance.' to '.$transaction->new_balance,
            'staff' => $transaction->staff?->name ?? 'Unknown',
            'reason' => $transaction->reason ?: 'No reason provided',
            'created_at' => $transaction->created_at,
        ]);

        $redemptions = $customer->redemptions->map(fn ($redemption) => [
            'action' => $redemption->reward_name.' redeemed',
            'balance' => 'Cycle '.$redemption->cycle_number,
            'staff' => $redemption->staff?->name ?? 'Unknown',
            'reason' => 'Reward redemption',
            'created_at' => $redemption->redeemed_at,
        ]);

        $history = $transactions->concat($redemptions)->sortByDesc('created_at')->values();

        return view('customer', compact('customer', 'history'));
    }
    public function scan(string $token) { $c=Customer::where('qr_token_hash',hash('sha256',$token))->where('account_status','active')->first(); abort_unless($c,404); return response()->json($this->customerData($c)); }
    private function customerData(Customer $c) {
        $redeemed=$c->redemptions()->where('cycle_number',$c->cycle_number)->pluck('reward_name')->all();
        $rules=\App\Models\Reward::where('is_active',true)->get()->keyBy('name');
        $upsizeThreshold=(int)($rules->get('Free Upsize')?->stamps_required??5);
        $coffeeThreshold=(int)($rules->get('Free Coffee')?->stamps_required??10);
        return ['id'=>$c->id,'name'=>$c->full_name,'code'=>$c->customer_code,'stamps'=>$c->active_stamps,'status'=>$c->account_status,'upsize'=>$c->active_stamps>=$upsizeThreshold&&!in_array('Free Upsize',$redeemed),'coffee'=>$c->active_stamps>=$coffeeThreshold&&!in_array('Free Coffee',$redeemed),'redeemed'=>$redeemed];
    }
    public function prepareStamp(Request $request, Customer $customer) {
        $current=Customer::query()->findOrFail($customer->id);
        if($current->account_status!=='active')return response()->json(['message'=>'This customer account is inactive.'],422);
        if($current->active_stamps>=10)return response()->json(['message'=>'The customer already has ten stamps. Redeem Free Coffee first.'],422);

        $pending=[
            'customer_id'=>(int)$current->id,
            'action'=>'add',
            'confirmation_token'=>(string)Str::uuid(),
            'idempotency_key'=>(string)Str::uuid(),
            'created_at'=>now()->timestamp,
        ];
        $request->session()->put('pending_stamp_action',$pending);

        return response()->json([
            'pending'=>true,
            'confirmation_token'=>$pending['confirmation_token'],
            'stamps'=>(int)$current->active_stamps,
            'message'=>'Stamp pending. Click Done – Another Scan to confirm and save it.',
        ]);
    }

    public function confirmStamp(Request $request, Customer $customer) {
        $data=$request->validate(['confirmation_token'=>['required','uuid']]);
        $pending=$request->session()->get('pending_stamp_action');

        if(!is_array($pending)
            || (int)($pending['customer_id']??0)!==(int)$customer->id
            || ($pending['action']??null)!=='add'
            || !is_string($pending['confirmation_token']??null)
            || !hash_equals($pending['confirmation_token'],$data['confirmation_token'])) {
            return response()->json(['message'=>'No matching pending stamp confirmation was found. Please scan the customer again.'],409);
        }

        if((int)($pending['created_at']??0)<now()->subMinutes(10)->timestamp) {
            $request->session()->forget('pending_stamp_action');
            return response()->json(['message'=>'This pending stamp expired. Please scan the customer again.'],409);
        }

        $response=$this->commitStamp($request,$customer,'add',(string)$pending['idempotency_key']);
        if($response->getStatusCode()<400) {
            $latest=$request->session()->get('pending_stamp_action');
            if(is_array($latest)&&hash_equals((string)($latest['confirmation_token']??''),$data['confirmation_token'])) {
                $request->session()->forget('pending_stamp_action');
            }
        }

        return $response;
    }

    public function cancelPendingStamp(Request $request, Customer $customer) {
        $pending=$request->session()->get('pending_stamp_action');
        if(is_array($pending)&&(int)($pending['customer_id']??0)===(int)$customer->id) {
            $request->session()->forget('pending_stamp_action');
        }

        return response()->json(['cancelled'=>true]);
    }

    public function stamp(Request $request, Customer $customer) {
        $d=$request->validate(['action'=>['required','in:void'],'idempotency_key'=>['required','uuid']]);
        return $this->commitStamp($request,$customer,'void',$d['idempotency_key']);
    }

    private function commitStamp(Request $request, Customer $customer, string $action, string $idempotencyKey) {
        try { $updated=DB::transaction(function() use($request,$customer,$action,$idempotencyKey) {
            $c=Customer::whereKey($customer->id)->lockForUpdate()->firstOrFail(); if($c->account_status!=='active') throw new \DomainException('This customer account is inactive.');
            if(StampTransaction::where('idempotency_key',$idempotencyKey)->exists()) return $c;
            $prev=$c->active_stamps; $next=$action==='add'?$prev+1:$prev-1;
            if($next<0) throw new \DomainException('There are no stamps to void.'); if($next>10) throw new \DomainException('The customer already has ten stamps. Redeem Free Coffee first.');
            $c->active_stamps=$next; $c->save();$cycle=$c->cycles()->firstOrCreate(['cycle_number'=>$c->cycle_number],['active_stamp_count'=>$prev,'started_at'=>$c->created_at??now(),'status'=>'active']);$cycle->update(['active_stamp_count'=>$next]);$transaction=$c->transactions()->create(['staff_id'=>$request->user()->id,'transaction_type'=>$action==='add'?'stamp_added':'stamp_voided','quantity'=>1,'previous_balance'=>$prev,'new_balance'=>$next,'reason'=>null,'idempotency_key'=>$idempotencyKey,'cycle_number'=>$c->cycle_number,'stamp_cycle_id'=>$cycle->id]);
            if($action==='add'){
                $notifications=app(CustomerEmailNotifications::class);
                $notifications->queueOnce($c,'stamp-added:'.$transaction->id,'stamp_updated',$next);
                foreach(\App\Models\Reward::where('is_active',true)->orderBy('stamps_required')->get() as $reward){
                    if($prev<$reward->stamps_required&&$next>=$reward->stamps_required){
                        $notifications->queueOnce($c,'reward-unlocked:'.$cycle->id.':'.$reward->id,'reward_unlocked',null,$reward->name);
                    }
                }
            }
            return $c;
        }); } catch(\DomainException $e) { return response()->json(['message'=>$e->getMessage()],422); } catch(\Throwable $e) { Log::error('Stamp transaction failed',['action'=>$action,'error_category'=>'transaction_failure','exception'=>$e::class]); return response()->json(['message'=>'Could not save this stamp. Please try again.'],500); }
        $this->syncWallet($updated);$balance=$updated->active_stamps.'/10';$verb=$action==='add'?'Stamp Added: ':'Stamp Voided: ';return response()->json(['message'=>$verb.$balance,'customer'=>$this->customerData($updated)]);
    }
    public function redeem(Request $request, Customer $customer) {
        $d=$request->validate(['reward'=>['required','string',Rule::exists('rewards','name')->where('is_active',true)]]);
        try { $c=DB::transaction(function() use($request,$customer,$d) {
            $c=Customer::whereKey($customer->id)->lockForUpdate()->firstOrFail(); $reward=\App\Models\Reward::where('name',$d['reward'])->where('is_active',true)->first(); if(!$reward)throw new \DomainException('This reward is not currently available.'); $threshold=$reward->stamps_required;
            if($c->account_status!=='active'||$c->active_stamps<$threshold) throw new \DomainException('This reward is not currently available.');
            if($c->redemptions()->where('cycle_number',$c->cycle_number)->where('reward_name',$d['reward'])->exists()) throw new \DomainException('This reward has already been redeemed in this cycle.');
            $upsizeThreshold=(int)(\App\Models\Reward::where('name','Free Upsize')->value('stamps_required')??5);
            if($reward->resets_cycle && $c->active_stamps>=$upsizeThreshold && !$c->redemptions()->where('cycle_number',$c->cycle_number)->where('reward_name','Free Upsize')->exists()) throw new \DomainException('Redeem the earned Free Upsize before completing this stamp cycle.');
            $cycle=$c->cycles()->firstOrCreate(['cycle_number'=>$c->cycle_number],['active_stamp_count'=>$c->active_stamps,'started_at'=>$c->created_at??now(),'status'=>'active']);
            $cycle->update(['active_stamp_count'=>$c->active_stamps]);
            $redemption=$c->redemptions()->create(['staff_id'=>$request->user()->id,'reward_id'=>$reward->id,'stamp_cycle_id'=>$cycle->id,'cycle_number'=>$c->cycle_number,'reward_name'=>$d['reward'],'redeemed_at'=>now()]);
            if($reward->resets_cycle) { $prev=$c->active_stamps;$cycle->update(['active_stamp_count'=>$prev,'status'=>'completed','completed_at'=>now()]);$c->active_stamps=0;$c->cycle_number++;$c->save();$c->cycles()->create(['cycle_number'=>$c->cycle_number,'active_stamp_count'=>0,'started_at'=>now(),'status'=>'active']);$c->transactions()->create(['staff_id'=>$request->user()->id,'transaction_type'=>'cycle_reset','quantity'=>0,'previous_balance'=>$prev,'new_balance'=>0,'reason'=>'Free Coffee redeemed; new cycle started.','idempotency_key'=>(string)Str::uuid(),'cycle_number'=>$c->cycle_number-1,'stamp_cycle_id'=>$cycle->id]); }
            app(CustomerEmailNotifications::class)->queueOnce($c,'reward-redeemed:'.$redemption->id,'reward_redeemed',null,$reward->name);
            return $c;
        }); } catch(\DomainException $e) { return response()->json(['message'=>$e->getMessage()],422); }
        $this->syncWallet($c);return response()->json(['message'=>$d['reward'].' redeemed successfully.','customer'=>$this->customerData($c)]);
    }
    public function activity(Request $request) {
        $query=StampTransaction::with(['customer','staff'])->latest();
        if($request->filled('type')) $query->where('transaction_type',$request->query('type'));
        if($request->filled('q')) { $q=strtolower($request->query('q')); $query->whereHas('customer',fn($b)=>$b->whereRaw('LOWER(full_name) LIKE ?', ['%'.$q.'%'])->orWhereRaw('LOWER(customer_code) LIKE ?', ['%'.$q.'%'])); }
        if($request->filled('date')) $query->whereDate('created_at',$request->query('date'));
        return view('activity',['transactions'=>$query->paginate(20)->withQueryString(),'redemptions'=>\App\Models\RewardRedemption::with(['customer','staff'])->latest('redeemed_at')->paginate(20,['*'],'rewards_page')->withQueryString()]);
    }
    private function syncWallet(Customer $customer):void{try{app(GoogleWalletService::class)->sync($customer);}catch(\Throwable $e){Log::warning('Google Wallet pass sync failed',['error_category'=>'wallet_sync_failure','exception'=>$e::class]);}}
}
