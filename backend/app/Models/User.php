<?php

declare(strict_types=1);

namespace App\Models;

use App\Accounts\CredentialProjection;
use Illuminate\Foundation\Auth\User as Authenticatable;

final class User extends Authenticatable
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $hidden = ['password'];

    protected $visible = CredentialProjection::USER_ATTRIBUTES;
}
