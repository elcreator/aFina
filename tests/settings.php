<?php

namespace AfinaTests\Settings {
    use Elcreator\aFina\Settings\SettingDecision;
    use Elcreator\aFina\Settings\SettingException;
    use Elcreator\aFina\Settings\SettingKey;
    use Elcreator\aFina\Settings\SettingState;
    use Elcreator\aFina\Settings\StoredSettingKind;

    /** Rules a package knew only from its configuration file: which service issues the invoices. */
    final class FakeRoutingKind extends StoredSettingKind
    {
        /** @var array<string, mixed> what the configuration file sets, by environment */
        public static array $file = [];

        /** @var list<string> */
        public static array $known = ['books', 'ledger'];

        /** @var list<string> */
        public static array $applied = [];

        public static ?\Throwable $failWrite = null;

        public static function key(string $environment = 'live'): SettingKey
        {
            return new SettingKey('invoice_routing', 'rules', $environment);
        }

        public function kind(): string
        {
            return 'invoice_routing';
        }

        protected function fileValue(SettingKey $key): mixed
        {
            return self::$file[$key->environment] ?? null;
        }

        protected function label(SettingKey $key): string
        {
            return 'Invoice routing (' . $key->environment . ')';
        }

        protected function where(SettingKey $key): string
        {
            return 'cms.settings.aExample.routing';
        }

        public function validate(SettingKey $key, mixed $value, SettingState $current, bool $remote): mixed
        {
            foreach (is_array($value) ? $value : [] as $rule) {
                if (!in_array($rule['provider'] ?? null, self::$known, true)) {
                    throw new SettingException(SettingException::INVALID, 'A rule names an unknown service.', $key);
                }
            }

            return $value;
        }

        public function write(SettingKey $key, mixed $value, SettingState $current, SettingDecision $decision): void
        {
            parent::write($key, $value, $current, $decision);

            if (self::$failWrite !== null) {
                throw self::$failWrite;
            }
        }

        public function applied(SettingKey $key, SettingDecision $decision): void
        {
            self::$applied[] = $key->environment;
        }

        public function watched(): iterable
        {
            return [self::key('live'), self::key('test')];
        }
    }
}

namespace {
    require_once __DIR__ . '/connections.php';

    use AfinaTests\Settings\FakeRoutingKind;
    use Elcreator\aFina\Events\SubscriptionRegistry;
    use Elcreator\aFina\Mappings\MappingRepository;
    use Elcreator\aFina\Security\Crypt;
    use Elcreator\aFina\Settings\EffectiveDate;
    use Elcreator\aFina\Settings\Kinds\ConnectionSettingKind;
    use Elcreator\aFina\Settings\Kinds\MappingSettingKind;
    use Elcreator\aFina\Settings\SettingChange;
    use Elcreator\aFina\Settings\SettingChanges;
    use Elcreator\aFina\Settings\SettingException;
    use Elcreator\aFina\Settings\SettingHistory;
    use Elcreator\aFina\Settings\SettingImpacts;
    use Elcreator\aFina\Settings\SettingKinds;
    use Elcreator\aFina\Settings\SettingProposal;
    use Elcreator\aFina\Settings\SettingRecorder;
    use Elcreator\aFina\Settings\SettingUses;
    use Illuminate\Container\Container;
    use Illuminate\Support\Facades\DB;
    use Psr\Log\LoggerInterface;

    /** The connection fixtures with the settings history, wired as the service provider does, and a package's own kind. */
    function afinaSettingsBoot(): Container
    {
        $app = afinaConnectionsBoot();
        [FakeRoutingKind::$file, FakeRoutingKind::$known, FakeRoutingKind::$applied, FakeRoutingKind::$failWrite] = [[], ['books', 'ledger'], [], null];

        foreach ([SettingHistory::class, SettingUses::class] as $class) {
            $app->singleton($class);
        }

        $app->singleton(SettingRecorder::class, static fn ($app) => new SettingRecorder($app->make(SettingHistory::class), static fn () => $app->make(Crypt::class)));

        $app->singleton(SettingKinds::class, static function ($app) {
            $kinds = new SettingKinds();
            $kinds->add(new ConnectionSettingKind($app));
            $kinds->add(new MappingSettingKind($app, $app->make(MappingRepository::class)));
            $kinds->add(new FakeRoutingKind($app->make(SettingRecorder::class)));

            return $kinds;
        });
        $app->singleton(SettingImpacts::class, static fn ($app) => new SettingImpacts($app->make(SubscriptionRegistry::class), $app->make(LoggerInterface::class)));
        $app->singleton(SettingChanges::class, static fn ($app) => new SettingChanges($app->make(SettingKinds::class), $app->make(SettingHistory::class), $app->make(SettingRecorder::class),
            $app->make(SettingImpacts::class), $app->make(LoggerInterface::class)));

        return $app;
    }

    function afinaSettings(): SettingChanges
    {
        return Container::getInstance()->make(SettingChanges::class);
    }

    function afinaSettingHistory(): SettingHistory
    {
        return Container::getInstance()->make(SettingHistory::class);
    }

    /**
     * Previews and applies in one go.
     *
     * @param list<SettingProposal> $proposals
     */
    function afinaDecide(array $proposals, ?EffectiveDate $effective = null, string $actor = 'manager:5', ?string $reason = 'new accountant'): SettingChange
    {
        return afinaSettings()->apply($proposals, afinaSettings()->preview($proposals, $effective)->token, $actor, $reason, $effective);
    }

    /** The reason a settings call was refused with, null when it was not. */
    function afinaSettingRefusal(callable $call): ?string
    {
        try {
            $call();
        } catch (SettingException $e) {
            return $e->reason;
        }

        return null;
    }

    /** The rows of tables, to tell whether anything in them changed. */
    function afinaRows(string ...$tables): string
    {
        return json_encode(array_map(static fn (string $table) => DB::table($table)->get()->sortBy(static fn ($row) => json_encode($row))->values(), $tables), JSON_THROW_ON_ERROR);
    }
}
