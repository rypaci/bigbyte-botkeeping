<?php

namespace App;

use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        // 'name', 'email', 'password',
        'name', 'email', 'password', 'lastname', 'firstname', 'middlename', 'dob', 'gender', 'address', 'country', 'phone', 'avatar', 'role', 'access_token',
    ];

    /**
     * The attributes that should be hidden for arrays.
     *
     * @var array
     */
    protected $hidden = [
        'password', 'remember_token',
    ];

    public function hasRole($role)
    {
        $roles = is_array($role) ? $role : [$role];
        $currentRole = strtolower(trim((string) $this->role));

        foreach ($roles as $allowedRole) {
            if ($currentRole === strtolower(trim((string) $allowedRole))) {
                return true;
            }
        }

        return false;
    }
}
