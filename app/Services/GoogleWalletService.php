<?php
namespace App\Services;

use App\Models\Customer;
use App\Models\GoogleWalletPass;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GoogleWalletService
{
    public function configured(): bool
    {
        return config('services.google_wallet.issuer_id') && config('services.google_wallet.class_id') && config('services.google_wallet.service_account_json');
    }

    public function saveUrl(Customer $customer): ?string
    {
        if (!$this->configured()) return null;
        $issuer = config('services.google_wallet.issuer_id');
        $class = config('services.google_wallet.class_id');
        $objectId = $issuer.'.'.preg_replace('/[^A-Za-z0-9._-]/', '-', $customer->customer_code);
        $customer->walletPass()->firstOrCreate([], ['issuer_id'=>$issuer,'class_id'=>str_contains($class,'.')?$class:$issuer.'.'.$class,'wallet_object_id'=>$objectId,'status'=>'pending']);
        $object = $this->objectPayload($customer, $objectId, str_contains($class,'.')?$class:$issuer.'.'.$class);
        $account = $this->account();
        $claims = ['iss'=>$account['client_email'],'aud'=>'google','typ'=>'savetowallet','iat'=>time(),'exp'=>time()+600,'origins'=>[config('app.url')],'payload'=>['loyaltyObjects'=>[$object]]];
        return 'https://pay.google.com/gp/v/save/'.$this->signedJwt($claims, $account['private_key']);
    }

    public function sync(Customer $customer): bool
    {
        if (!$this->configured()) return false;
        $pass = $customer->walletPass;
        if (!$pass) return false;
        $account = $this->account();
        $token = $this->apiToken($account);
        $response = Http::withToken($token)->acceptJson()->patch('https://walletobjects.googleapis.com/walletobjects/v1/loyaltyObject/'.rawurlencode($pass->wallet_object_id), $this->objectPayload($customer, $pass->wallet_object_id, $pass->class_id));
        if ($response->status() === 404) { $pass->update(['status'=>'pending']); return false; }
        if (!$response->successful()) throw new RuntimeException('Google Wallet update failed with HTTP '.$response->status().'.');
        $pass->update(['status'=>'active','last_synced_at'=>now()]);
        return true;
    }

    private function objectPayload(Customer $customer, string $id, string $classId): array
    {
        $rewards=$customer->redemptions()->where('cycle_number',$customer->cycle_number)->pluck('reward_name')->all();
        $rewardText=$customer->active_stamps>=10?'Free Coffee available':($customer->active_stamps>=5&&!in_array('Free Upsize',$rewards)?'Free Upsize available':'Next reward at '.($customer->active_stamps<5?5:10).' stamps');
        return ['id'=>$id,'classId'=>$classId,'state'=>'ACTIVE','accountId'=>$customer->customer_code,'accountName'=>$customer->display_name,'barcode'=>['type'=>'QR_CODE','value'=>$customer->qr_secret,'alternateText'=>$customer->customer_code],'loyaltyPoints'=>['label'=>'Stamps','balance'=>['int'=>$customer->active_stamps]],'textModulesData'=>[['header'=>'Rewards','body'=>$rewardText]]];
    }

    private function account(): array
    {
        $json=base64_decode((string)config('services.google_wallet.service_account_json'),true);
        $account=json_decode($json?:'',true);
        if (!is_array($account)||empty($account['client_email'])||empty($account['private_key'])) throw new RuntimeException('Google Wallet service account settings are invalid.');
        return $account;
    }
    private function apiToken(array $account): string
    {
        $jwt=$this->signedJwt(['iss'=>$account['client_email'],'scope'=>'https://www.googleapis.com/auth/wallet_object.issuer','aud'=>'https://oauth2.googleapis.com/token','iat'=>time(),'exp'=>time()+3600],$account['private_key']);
        $response=Http::asForm()->post('https://oauth2.googleapis.com/token',['grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer','assertion'=>$jwt])->throw()->json();
        return $response['access_token']??throw new RuntimeException('Google Wallet did not return an API token.');
    }
    private function signedJwt(array $claims, string $privateKey): string
    {
        $encode=fn($value)=>rtrim(strtr(base64_encode(json_encode($value,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)),'+/','-_'),'=');
        $head=$encode(['alg'=>'RS256','typ'=>'JWT']); $body=$encode($claims); $data=$head.'.'.$body;
        if(!openssl_sign($data,$signature,$privateKey,OPENSSL_ALGO_SHA256)) throw new RuntimeException('Could not sign the Google Wallet token.');
        return $data.'.'.rtrim(strtr(base64_encode($signature),'+/','-_'),'=');
    }
}
