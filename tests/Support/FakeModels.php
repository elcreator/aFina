<?php

namespace AfinaTests\Fake;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

// Against the real sCommerce the fakes extend its models, as its typed payment API requires.
class_alias(PHP_VERSION_ID >= 80400 && class_exists('Seiger\sCommerce\Models\sOrder') ? \Seiger\sCommerce\Models\sOrder::class : Model::class, __NAMESPACE__ . '\FakeOrderBase');
class_alias(PHP_VERSION_ID >= 80400 && class_exists('Seiger\sCommerce\Models\sOrderPayment') ? \Seiger\sCommerce\Models\sOrderPayment::class : Model::class, __NAMESPACE__ . '\FakeOrderPaymentBase');

/** Stand-in for the engine order model: same table and casts, no engine needed. */
class FakeOrder extends FakeOrderBase
{
    use SoftDeletes;

    protected $table = 's_orders';
    protected $guarded = [];
    protected $casts = ['user_info' => 'array', 'delivery_info' => 'array', 'products' => 'array', 'meta' => 'array', 'payment_info' => 'array'];
}

class FakeOrderPayment extends FakeOrderPaymentBase
{
    protected $table = 's_order_payments';
    protected $guarded = [];
}
