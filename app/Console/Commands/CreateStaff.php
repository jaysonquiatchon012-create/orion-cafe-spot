<?php
namespace App\Console\Commands;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
class CreateStaff extends Command {
    protected $signature='staff:create {name} {email} {--role=staff}';
    protected $description='Create an authorized ORION staff account without public registration';
    public function handle(): int {
        $role=$this->option('role'); if(!in_array($role,['admin','staff'],true)){ $this->error('Role must be admin or staff.'); return self::FAILURE; }
        if(User::where('email',$this->argument('email'))->exists()){ $this->error('That email already has an account.'); return self::FAILURE; }
        $password=$this->secret('Temporary password (12 characters minimum)'); if(strlen((string)$password)<12){$this->error('Password must be at least 12 characters.');return self::FAILURE;}
        User::create(['name'=>$this->argument('name'),'email'=>$this->argument('email'),'password'=>Hash::make($password),'role'=>$role,'account_status'=>'active']);
        $this->info("Created {$role} account for {$this->argument('email')}."); return self::SUCCESS;
    }
}
