<?php
namespace App\Console\Commands;
use App\Models\User;
use Illuminate\Console\Command;
class BootstrapAdmin extends Command {
    protected $signature='orion:bootstrap-admin';
    protected $description='Create the first administrator from one-time deployment secrets';
    public function handle(): int {
        $email=env('ORION_BOOTSTRAP_ADMIN_EMAIL'); $password=env('ORION_BOOTSTRAP_ADMIN_PASSWORD'); $name=env('ORION_BOOTSTRAP_ADMIN_NAME');
        if(!$email&&!$password&&!$name) return self::SUCCESS;
        if(!$email||!$password||!$name||strlen($password)<12){$this->error('Bootstrap admin settings are incomplete or password is too short.');return self::FAILURE;}
        if(User::where('role','admin')->exists()) return self::SUCCESS;
        if(User::where('email',$email)->exists()){$this->error('Bootstrap email is already assigned to a non-admin account.');return self::FAILURE;}
        User::create(['name'=>$name,'email'=>$email,'password'=>$password,'role'=>'admin','account_status'=>'active']);
        $this->info('Initial administrator created. Remove the bootstrap secrets from the hosting environment.');return self::SUCCESS;
    }
}
