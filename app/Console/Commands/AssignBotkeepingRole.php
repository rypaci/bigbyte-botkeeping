<?php

namespace App\Console\Commands;

use App\User;
use Illuminate\Console\Command;

class AssignBotkeepingRole extends Command
{
    protected $signature = 'botkeeping:user-role {email : The Botkeeping login email} {role : user, admin, branch_manager, or farm_operator}';

    protected $description = 'Assign a role to a Botkeeping web account';

    public function handle()
    {
        $role = strtolower(trim((string) $this->argument('role')));
        $roles = ['user', 'admin', 'branch_manager', 'farm_operator'];
        if (!in_array($role, $roles, true)) {
            $this->error('Role must be one of: ' . implode(', ', $roles) . '.');
            return 1;
        }

        $email = strtolower(trim((string) $this->argument('email')));
        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
        if (!$user) {
            $this->error('No Botkeeping account was found for that email.');
            return 1;
        }

        if ($user->hasRole('admin') && $role !== 'admin' &&
            User::whereRaw('LOWER(TRIM(role)) = ?', ['admin'])->count() <= 1) {
            $this->error('At least one administrator must remain in Botkeeping.');
            return 1;
        }

        $user->role = $role;
        $user->save();

        $this->info('Assigned ' . $role . ' role to ' . $user->email . '.');
        return 0;
    }
}
