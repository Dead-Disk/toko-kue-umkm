<?php

namespace App\Models;

use Database\Factories\CustomerChatGrantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'token_hash',
    'order_code',
    'thread_id',
    'phone',
    'pin_fingerprint',
    'verified_at',
    'expires_at',
])]
class CustomerChatGrant extends Model
{
    /** @use HasFactory<CustomerChatGrantFactory> */
    use HasFactory;

    /** @var array<int, string> */
    protected $hidden = [
        'token_hash',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'verified_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }
}
