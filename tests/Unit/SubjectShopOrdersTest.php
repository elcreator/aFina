<?php

use Elcreator\aFina\Console\SubjectEraseCommand;
use Elcreator\aFina\Console\SubjectFindCommand;
use Elcreator\aFina\Privacy\CmsUsers;
use Elcreator\aFina\Privacy\ShopOrders;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\Privacy\SubjectSelector;
use Illuminate\Console\OutputStyle;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** The sCommerce order table as the subject tools read it, and Evolution CMS user profiles. */
function afinaK67Tables(): void
{
    Schema::dropIfExists('s_orders');
    Schema::create('s_orders', function (Blueprint $t) {
        $t->id();
        $t->string('uuid')->nullable();
        $t->unsignedBigInteger('user_id')->default(0);
        $t->text('user_info')->nullable();
        $t->decimal('cost', 12, 5)->default(0);
        $t->timestamps();
        $t->softDeletes();
    });
    Schema::dropIfExists('user_attributes');
    Schema::create('user_attributes', function (Blueprint $t) {
        $t->increments('id');
        $t->unsignedInteger('internalKey')->default(0);
        $t->string('email')->default('');
    });
}

function afinaK67Order(int $id, int $userId, string $email, array $extra = []): array
{
    return array_replace(['id' => $id, 'uuid' => "order-{$id}", 'user_id' => $userId, 'user_info' => json_encode(['name' => 'Jana', 'email' => $email, 'phone' => '+421900']),
        'cost' => 10, 'created_at' => '2026-10-19 10:00:00', 'updated_at' => '2026-10-19 10:00:00', 'deleted_at' => null], $extra);
}

function afinaK67Run($command, array $args, array $params = []): array
{
    $output = new BufferedOutput();
    $input = new ArrayInput($args, $command->getDefinition());
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, $output));

    return [$command->handle(...$params), $output->fetch()];
}

beforeEach(function () {
    $this->app = afinaBoot();
    $this->data = new SubjectData();
    $this->jana = new SubjectSelector([['type' => 'evo_user', 'id' => '42']], ['jana@example.com']);
});

afterEach(function () {
    Schema::dropIfExists('s_orders');
    Schema::dropIfExists('user_attributes');
});

it('lists no sCommerce orders and changes nothing without sCommerce', function () {
    $found = $this->data->find($this->jana);
    $erased = $this->data->erase($this->jana, 'dpo', 'request');

    expect(array_keys($found['rows']))->toBe(SubjectData::LOCATIONS)
        ->and($found['needs_review'])->not->toHaveKey(ShopOrders::LOCATION)
        ->and($erased['needs_review'])->not->toHaveKey(ShopOrders::LOCATION);
});

it('finds the sCommerce orders of the subject by user id and by the email in the order snapshot', function () {
    afinaK67Tables();
    DB::table('s_orders')->insert([
        afinaK67Order(1, 42, 'jana@example.com'),
        afinaK67Order(2, 0, ' Jana@Example.COM '),
        afinaK67Order(3, 7, 'xjana@example.com'),
        afinaK67Order(4, 420, 'petr@example.com'),
        afinaK67Order(5, 42, 'old@example.com', ['deleted_at' => '2026-11-01 00:00:00']),
        afinaK67Order(6, 0, 'jana@example.com.evil'),
    ]);

    $found = $this->data->find($this->jana);
    $orders = $found['rows'][ShopOrders::LOCATION];
    $export = $this->data->export($this->jana);

    expect(array_column($orders, 'id'))->toBe(['1', '2', '5'])
        ->and(array_column($orders, 'matched_by'))->toBe([['user_id', 'email'], ['email'], ['user_id']])
        ->and($orders[2]['deleted_at'])->not->toBeNull()
        ->and($found['needs_review'][ShopOrders::LOCATION])->toBe(['rows' => [
            ['id' => '1', 'reason' => ShopOrders::REASON], ['id' => '2', 'reason' => ShopOrders::REASON], ['id' => '5', 'reason' => ShopOrders::REASON],
        ], 'overflow' => 0, 'next' => null])
        ->and(array_column($export['locations'][ShopOrders::LOCATION], 'id'))->toBe(['1', '2', '5'])
        ->and(json_encode($export))->not->toContain('+421900')
        // An order shares no id with a customer of the same number.
        ->and($this->data->find(new SubjectSelector([['type' => 'customer', 'id' => '42']]))['rows'][ShopOrders::LOCATION])->toBe([]);
});

it('finds an order whose snapshot email has non-ASCII characters, escaped or not', function () {
    afinaK67Tables();
    DB::table('s_orders')->insert([
        afinaK67Order(1, 0, 'jána@example.com'),
        ['user_info' => json_encode(['email' => 'JÁNA@example.com'], JSON_UNESCAPED_UNICODE)] + afinaK67Order(2, 0, ''),
        afinaK67Order(3, 0, 'jano@example.com'),
    ]);

    $orders = $this->data->find(new SubjectSelector([], ['jána@example.com']))['rows'][ShopOrders::LOCATION];

    expect(array_column($orders, 'id'))->toBe(['1', '2']);
});

it('finds an order whose snapshot email has a character JSON escapes', function () {
    afinaK67Tables();
    DB::table('s_orders')->insert([
        afinaK67Order(1, 0, 'a/b@example.com'),
        ['user_info' => json_encode(['email' => "O'Brien@example.com"], JSON_HEX_APOS)] + afinaK67Order(2, 0, ''),
        afinaK67Order(3, 0, 'a-b@example.com'),
    ]);

    $slash = $this->data->find(new SubjectSelector([], ['A/B@example.com']))['rows'][ShopOrders::LOCATION];
    $apostrophe = $this->data->find(new SubjectSelector([], ["o'brien@example.com"]))['rows'][ShopOrders::LOCATION];

    expect(array_column($slash, 'id'))->toBe(['1'])->and(array_column($apostrophe, 'id'))->toBe(['2']);
});

it('keeps every order id of an erasure, not only the first review page', function () {
    afinaK67Tables();
    $count = SubjectData::REVIEW_LIMIT + 2;
    DB::table('s_orders')->insert(array_map(static fn (int $id) => afinaK67Order($id, 42, 'jana@example.com'), range(1, $count)));

    $result = $this->data->erase($this->jana, 'dpo', 'request');
    $stored = json_decode(DB::table('afina_erasures')->where('id', $result['erasure_id'])->value('needs_review'), true)[ShopOrders::LOCATION];

    expect($stored['ids'])->toBe(array_map('strval', range(1, $count)))
        ->and($stored['rows'])->toHaveCount(SubjectData::REVIEW_LIMIT)->and($stored['overflow'])->toBe(2)
        ->and($result['needs_review'][ShopOrders::LOCATION])->not->toHaveKey('ids');
});

it('never writes to the sCommerce orders on erase and lists each for review', function () {
    afinaK67Tables();
    DB::table('s_orders')->insert([afinaK67Order(1, 42, 'jana@example.com'), afinaK67Order(2, 0, 'JANA@example.com'), afinaK67Order(3, 7, 'petr@example.com')]);
    $before = DB::table('s_orders')->orderBy('id')->get()->map(static fn ($r) => (array) $r)->all();
    $writes = [];
    DB::listen(function ($query) use (&$writes) {
        if (str_contains($query->sql, 's_orders') && !str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            $writes[] = $query->sql;
        }
    });

    $result = $this->data->erase($this->jana, 'dpo', 'request');
    $stored = json_decode(DB::table('afina_erasures')->where('id', $result['erasure_id'])->value('needs_review'), true);
    $expected = ['rows' => [['id' => '1', 'reason' => 'kept_by_scommerce'], ['id' => '2', 'reason' => 'kept_by_scommerce']], 'overflow' => 0, 'next' => null];

    expect($writes)->toBe([])
        ->and(DB::table('s_orders')->orderBy('id')->get()->map(static fn ($r) => (array) $r)->all())->toBe($before)
        ->and($result['needs_review'][ShopOrders::LOCATION])->toBe($expected)
        ->and($stored[ShopOrders::LOCATION])->toBe($expected + ['ids' => ['1', '2']])
        ->and(DB::table('afina_erasure_review')->where('location', ShopOrders::LOCATION)->count())->toBe(0)
        ->and(fn () => $this->data->decide($result['erasure_id'], ShopOrders::LOCATION, '1', 'erase', 'dpo', 'request', 'v'))
        ->toThrow(InvalidArgumentException::class);
});

it('counts the orders past the review page without a cursor', function () {
    afinaK67Tables();
    DB::table('s_orders')->insert(array_map(static fn (int $id) => afinaK67Order($id, 42, 'jana@example.com'), range(1, SubjectData::REVIEW_LIMIT + 2)));

    [$code, $out] = afinaK67Run(new SubjectEraseCommand(), ['--user' => '42', '--force' => true, '--actor' => 'dpo', '--reason' => 'request'], [$this->data]);
    $review = $this->data->find($this->jana)['needs_review'][ShopOrders::LOCATION];

    expect($code)->toBe(0)
        ->and($review['overflow'])->toBe(2)->and($review['next'])->toBeNull()->and($review['rows'])->toHaveCount(SubjectData::REVIEW_LIMIT)
        ->and($out)->toContain('scommerce.orders  1 kept_by_scommerce')
        ->and($out)->toContain('scommerce.orders  +2 more')
        ->and($out)->not->toContain('--location=scommerce.orders');
});

it('reaches the orders of the Evolution CMS user an email names from the console', function () {
    afinaK67Tables();
    DB::table('user_attributes')->insert(['internalKey' => 42, 'email' => 'Jana@Example.com']);
    DB::table('s_orders')->insert([afinaK67Order(1, 42, 'other@example.com'), afinaK67Order(2, 0, 'jana@example.com')]);

    [$code, $out] = afinaK67Run(new SubjectFindCommand(), ['--email' => 'jana@example.com'], [$this->data]);

    expect($code)->toBe(0)
        ->and($out)->toContain('scommerce.orders  2')
        ->and($out)->toContain('scommerce.orders  1 kept_by_scommerce')
        ->and($out)->not->toContain('+421900');
});

it('finds guest orders by the profile email of a user named only by id', function () {
    afinaK67Tables();
    DB::table('user_attributes')->insert(['internalKey' => 42, 'email' => 'Jana@Example.com']);
    DB::table('s_orders')->insert([afinaK67Order(1, 0, 'jana@example.com'), afinaK67Order(2, 0, 'other@example.com')]);

    $orders = $this->data->find(new SubjectSelector([['type' => 'evo_user', 'id' => '42']]))['rows'][ShopOrders::LOCATION];

    expect(array_column($orders, 'id'))->toBe(['1'])->and($orders[0]['matched_by'])->toBe(['email']);
});

it('reads the profile email and the orders from the selected connection, not the default one', function () {
    afinaK67Tables();
    DB::table('s_orders')->insert([afinaK67Order(1, 0, 'default@example.com')]);
    DB::table('user_attributes')->insert(['internalKey' => 42, 'email' => 'default@example.com']);

    DB::connectUsing('other', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $other = Schema::connection('other');
    $other->create('s_orders', function (Blueprint $t) {
        $t->id();
        $t->string('uuid')->nullable();
        $t->unsignedBigInteger('user_id')->default(0);
        $t->text('user_info')->nullable();
        $t->decimal('cost', 12, 5)->default(0);
        $t->timestamps();
        $t->softDeletes();
    });
    $other->create('user_attributes', function (Blueprint $t) {
        $t->increments('id');
        $t->unsignedInteger('internalKey')->default(0);
        $t->string('email')->default('');
    });
    DB::connection('other')->table('s_orders')->insert([afinaK67Order(7, 0, 'other@example.com')]);
    DB::connection('other')->table('user_attributes')->insert(['internalKey' => 42, 'email' => 'other@example.com']);

    $shopOrders = new ReflectionMethod(SubjectData::class, 'shopOrders');
    $locals = [['evo_user', '42', 'x']];
    $viaOther = $shopOrders->invoke(null, $locals, [], 'other');
    $viaDefault = $shopOrders->invoke(null, $locals, [], null);

    expect(array_column($viaOther, 'id'))->toBe(['7'])
        ->and(array_column($viaDefault, 'id'))->toBe(['1'])
        ->and(CmsUsers::idsByEmail('other@example.com', 'other'))->toBe(['42'])
        ->and(CmsUsers::idsByEmail('other@example.com'))->toBe([]);
});
