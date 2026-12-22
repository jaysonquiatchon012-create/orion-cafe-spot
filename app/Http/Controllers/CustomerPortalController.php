<?php
namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Feedback;
use App\Models\StampCycle;
use App\Services\GoogleWalletService;
use App\Services\CustomerEmailNotifications;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class CustomerPortalController extends Controller
{
    public function home(){return view('customer.home');}
    public function registrationForm(Request $request){$request->session()->put('customer_registration_key',Str::random(40));return view('customer.register',['formKey'=>$request->session()->get('customer_registration_key')]);}
    public function register(Request $request){
        foreach(['first_name','last_name'] as $field){$value=$request->input($field);if(is_string($value)){$normalized=preg_replace('/\s+/u',' ',$value);if(is_string($normalized))$request->merge([$field=>trim($normalized)]);}}
        $email=$request->input('email');
        if(is_string($email))$request->merge(['email'=>mb_strtolower(trim($email))]);
        $data=$request->validate([
            'first_name'=>['required','string','max:60','regex:/^[\pL\pM][\pL\pM .\'-]*$/u'],
            'last_name'=>['required','string','max:60','regex:/^[\pL\pM][\pL\pM .\'-]*$/u'],
            'birthday'=>['required','date_format:Y-m-d','before_or_equal:today','after:1900-01-01'],
            'email'=>['required','string','email:rfc','max:255',function($attribute,$value,$fail){
                if(Customer::query()->whereRaw('LOWER(TRIM(email)) = ?', [mb_strtolower(trim($value))])->exists())$fail('This email address already has a loyalty card. Please use another email address or ask cafe staff for help.');
            }],
            'registration_key'=>['required','string','size:40'],
        ]);
        $expected=$request->session()->get('customer_registration_key');
        abort_unless($expected && hash_equals($expected,$data['registration_key']),419,'This registration form was already submitted or expired. Please start again.');
        $first=trim(preg_replace('/\s+/u',' ',$data['first_name']));$last=trim(preg_replace('/\s+/u',' ',$data['last_name']));
        $request->session()->forget('customer_registration_key');
        $access=bin2hex(random_bytes(32));$qr=bin2hex(random_bytes(32));
        try{$customer=DB::transaction(function()use($first,$last,$data,$access,$qr){
            do{$code='ORN-'.Str::upper(Str::random(7));}while(Customer::where('customer_code',$code)->exists());
            $c=Customer::create(['customer_code'=>$code,'first_name'=>$first,'last_name'=>$last,'full_name'=>$first.' '.$last,'birthday'=>$data['birthday'],'email'=>$data['email'],'account_status'=>'active','active_stamps'=>0,'cycle_number'=>1,'qr_secret'=>$qr,'qr_token_hash'=>hash('sha256',$qr),'card_access_token_hash'=>hash('sha256',$access)]);
            $c->cycles()->create(['cycle_number'=>1,'active_stamp_count'=>0,'started_at'=>now(),'status'=>'active']);
            app(CustomerEmailNotifications::class)->queueOnce($c,'welcome:'.$c->id,'welcome');
            return $c;
        });}catch(\Illuminate\Database\QueryException $e){
            if(in_array($e->getCode(),['23000','23505'],true)&&Customer::query()->whereRaw('LOWER(TRIM(email)) = ?', [mb_strtolower(trim($data['email']))])->exists())return back()->withInput()->withErrors(['email'=>'This email address already has a loyalty card. Please use another email address or ask cafe staff for help.']);
            throw $e;
        }
        return redirect()->route('customer.welcome',['accessToken'=>$access]);
    }
    public function welcome(string $accessToken){$customer=$this->findByAccess($accessToken);return $this->privateView('customer.welcome',['customer'=>$customer,'accessToken'=>$accessToken]);}
    public function card(string $accessToken){
        $customer=$this->findByAccess($accessToken);$walletConfigured=app(GoogleWalletService::class)->configured();
        $relations=['redemptions'=>fn($q)=>$q->where('cycle_number',$customer->cycle_number)];
        if($walletConfigured)$relations[]='walletPass';
        $customer->load($relations);
        return $this->privateView('customer.card',['customer'=>$customer,'accessToken'=>$accessToken,'walletConfigured'=>$walletConfigured]);
    }
    public function cardStatus(string $accessToken){$c=$this->findByAccess($accessToken);$redeemed=$c->redemptions()->where('cycle_number',$c->cycle_number)->pluck('reward_name')->all();return response()->json(['stamps'=>$c->active_stamps,'cycle'=>$c->cycle_number,'status'=>$c->account_status,'upsize'=>$c->active_stamps>=5&&!in_array('Free Upsize',$redeemed),'upsize_redeemed'=>in_array('Free Upsize',$redeemed),'coffee'=>$c->active_stamps>=10,'updated_at'=>$c->updated_at->toIso8601String()])->header('Cache-Control','private, no-store, max-age=0');}
    public function wallet(string $accessToken,GoogleWalletService $wallet){
        $customer=$this->findByAccess($accessToken);
        if(!$wallet->configured())return redirect()->route('customer.card',$accessToken)->with('wallet_error','Google Wallet is not configured yet. Your web loyalty card is ready to use.');
        try{return redirect()->away($wallet->saveUrl($customer));}
        catch(Throwable $e){Log::warning('Google Wallet pass creation failed.',['error_category'=>'wallet_pass_creation_failure','exception'=>$e::class]);return redirect()->route('customer.card',$accessToken)->with('wallet_error','The wallet pass could not be prepared. Your loyalty card is still available here.');}
    }
    public function wifi(){return view('customer.wifi',['ssid'=>config('services.orion_wifi.ssid'),'password'=>config('services.orion_wifi.password')]);}
    public function feedbackForm(Request $request,?string $accessToken=null){$customer=$accessToken?$this->findByAccess($accessToken):null;return view('customer.feedback',['customer'=>$customer,'accessToken'=>$accessToken]);}
    public function submitFeedback(Request $request,?string $accessToken=null){
        $data=$request->validate(['category'=>['required','in:Food and Drinks,Coffee,Customer Service,Store Experience,Suggestions,Other'],'rating'=>['required','integer','between:1,5'],'message'=>['required','string','min:5','max:1500']]);
        $customer=$accessToken?$this->findByAccess($accessToken):null;Feedback::create(['customer_id'=>$customer?->id,...$data]);
        return $accessToken?redirect()->route('customer.card.feedback',$accessToken)->with('success','Thanks for sharing your feedback.') : redirect()->route('customer.feedback')->with('success','Thanks for sharing your feedback.');
    }
    private function findByAccess(string $token):Customer{$hash=hash('sha256',$token);$c=Customer::where('card_access_token_hash',$hash)->first();abort_unless($c&&$c->account_status==='active',404);return $c;}
    private function privateView(string $view,array $data){return response()->view($view,$data)->header('Cache-Control','private, no-store, max-age=0')->header('Referrer-Policy','no-referrer')->header('X-Robots-Tag','noindex, nofollow');}
}
