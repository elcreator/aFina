<?php

namespace AfinaTests\Fake;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Stand-in for the engine order model: same table and casts, no engine needed. */
class FakeOrder extends Model
{
    use SoftDeletes;

    protected $table = 's_orders';
    protected $guarded = [];
    protected $casts = ['user_info' => 'array', 'delivery_info' => 'array', 'products' => 'array', 'meta' => 'array', 'payment_info' => 'array'];
}

class FakeOrderPayment extends Model
{
    protected $table = 's_order_payments';
    protected $guarded = [];
}
