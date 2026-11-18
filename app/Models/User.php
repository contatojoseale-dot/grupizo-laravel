<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable([
    'email',
    'password_hash',
    'profile_type',
    'first_name',
    'last_name',
    'company_name',
    'document_hash',
    'document_encrypted',
    'email_verified_at',
    'plan_code',
    'locale',
    'session_version',
    'totp_secret_ciphertext',
    'totp_enabled_at',
    'totp_last_step',
])]
#[Hidden([
    'password_hash',
    'document_encrypted',
    'totp_secret_ciphertext',
])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;
    use Notifiable;

    public function getAuthPasswordName(): string
    {
        return 'password_hash';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'totp_enabled_at' => 'datetime',
            'password_hash' => 'hashed',
            'session_version' => 'integer',
            'totp_last_step' => 'integer',
        ];
    }
}
