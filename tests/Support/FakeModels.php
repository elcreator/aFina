<?php

namespace AfinaTests\Fake;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** The order of sCommerce after 1.4.2, whose pay link takes only the order's own method. */
abstract class FakeCollectingOrder extends Model
{
    public function allowsPaymentCollection(): bool
    {
        return true;
    }
}

// Against the real sCommerce the fakes extend its models, as its typed payment API requires.
class_alias(match (true) {
    afinaRealSCommerce() => \Seiger\sCommerce\Models\sOrder::class,
    getenv('AFINA_TEST_SCOMMERCE') === '1.4' => Model::class,
    default => FakeCollectingOrder::class,
}, __NAMESPACE__ . '\FakeOrderBase');
class_alias(afinaRealSCommerce() ? \Seiger\sCommerce\Models\sOrderPayment::class : Model::class, __NAMESPACE__ . '\FakeOrderPaymentBase');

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
