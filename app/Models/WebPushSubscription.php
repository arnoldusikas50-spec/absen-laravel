<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $user_id
 * @property string $endpoint
 * @property string $endpoint_hash
 * @property string $p256dh
 * @property string $auth
 * @property string|null $user_agent
 */
class WebPushSubscription extends Model
{
    protected $table = 'web_push_subscriptions';

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'endpoint',
        'endpoint_hash',
        'p256dh',
        'auth',
        'user_agent',
    ];

    /** @var list<string> */
    protected $hidden = [
        'p256dh',
        'auth',
        'endpoint',
    ];
}
