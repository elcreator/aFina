<?php

require_once __DIR__ . '/../manager.php';

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connectors\ConnectorInterface;
use Elcreator\aFina\Connectors\ConnectorManifest;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Connectors\MappingCheck;
use Elcreator\aFina\Connectors\MappingCheckFailed;
use Elcreator\aFina\Connectors\MappingValueValidator;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Mcp\Tools\MappingSaveTool;
use Illuminate\Support\Facades\DB;

/**
 * K28: a connector's optional check of a mapping value. The manager form and afina.mapping.save
 * refuse an invalid value with the connector's translated reason and save nothing, so the missing
 * key is not "Mapped now"; a connector without the check keeps the old behaviour.
 */

/** Product ids are numbers; the ref VASE-STONE is product 8; "down" cannot be checked. */
final class AfinaValidatingConnector implements ConnectorInterface, MappingValueValidator
{
    /** @var list<array{string, string, mixed}> */
    public static array $calls = [];

    public function capabilities(ConnectionInterface $connection): array
    {
        return [];
    }

    public function health(ConnectionInterface $connection): array
    {
        return [];
    }

    public function validateMapping(ConnectionInterface $connection, string $domain, string $siteValue, mixed $serviceValue): MappingCheck
    {
        self::$calls[] = [$domain, $siteValue, $serviceValue];

        if ($domain !== 'product_sku') {
            return MappingCheck::valid();
        }

        return match (true) {
            $serviceValue === 'down' => throw new RuntimeException('connect timeout api_key=secret'),
            $serviceValue === 'forbidden' => throw new MappingCheckFailed(MappingCheckFailed::PERMISSION_DENIED, '403 for user api-secret'),
            $serviceValue === 'odd' => throw new MappingCheckFailed('no_such_reason', 'odd answer secret'),
            is_string($serviceValue) && ctype_digit($serviceValue) => MappingCheck::normalized((int) $serviceValue),
            is_int($serviceValue) => MappingCheck::valid(),
            $serviceValue === 'VASE-STONE' => MappingCheck::invalid('A product_sku value is the numeric Dolibarr product id.', 'fakeconn::global.mapping_ref',
                ['ref' => 'VASE-STONE', 'id' => 8], 8),
            default => MappingCheck::invalid('A product_sku value is the numeric Dolibarr product id; :value is not one.', 'fakeconn::global.missing_key', ['value' => (string) $serviceValue]),
        };
    }
}

/** A registered connector without the check. */
final class AfinaPlainConnector implements ConnectorInterface
{
    public function capabilities(ConnectionInterface $connection): array
    {
        return [];
    }

    public function health(ConnectionInterface $connection): array
    {
        return [];
    }
}

function afinaValidationManifest(string $id, string $class): ConnectorManifest
{
    return new ConnectorManifest($id, 'fakeconn::global.label', 'elcreator/fake', '1.0.0', 'erp', ['product_sku'], [], [], [], ['live'], $class);
}

beforeEach(function () {
    $this->app = afinaManagerBoot();
    AfinaValidatingConnector::$calls = [];
    $this->app->make('translator')->addLines(['global.mapping_ref' => 'Enter the numeric Dolibarr product id; product :id has the ref :ref.'], 'en', 'fakeconn');
    $this->app->make(ConnectorRegistry::class)->register(afinaValidationManifest('dolibarr', AfinaValidatingConnector::class));
    $this->app->make(ConnectorRegistry::class)->register(afinaValidationManifest('plainerp', AfinaPlainConnector::class));
    $this->connection = afinaMcpConnection();

    $this->app->make(SubscriptionRegistry::class)->subscribe('adolibarr.erp', ['OrderCreated'], $this->connection->id());
    afinaMcpDelivery(afinaMcpEvent('813'), 'adolibarr.erp', ['status' => DeliveryStatus::DEAD, 'error_code' => 'UNMAPPED_PRODUCT', 'completed_at' => Carbon::now(),
        'last_error' => 'PermanentIntegrationException: UNMAPPED_PRODUCT: SKU VASE [product_sku:VASE]']);
});

afterEach(function () {
    Carbon::setTestNow();
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

function afinaValidationSave(string $connection, string $value, array $extra = []): array
{
    return afinaMcpCall(MappingSaveTool::class, $extra + ['connection' => $connection, 'domain' => 'product_sku', 'key' => 'VASE', 'value' => $value, 'reason' => 'owner']);
}

it('refuses an invalid value in the manager with the connector\'s translated reason and saves nothing', function () {
    $refused = afinaManagerPost('mappingSave', ['connection' => $this->connection->id(), 'domain' => 'product_sku', 'key' => 'VASE', 'value' => 'VASE-STONE', 'reason' => 'owner']);
    $page = afinaManagerGet(['tab' => 'mappings', 'connection' => $this->connection->id()]);

    expect($refused->getStatusCode())->toBe(422)
        ->and((string) $refused->getContent())->toContain('Please check the form.')
        ->toContain('Enter the numeric Dolibarr product id; product 8 has the ref VASE-STONE.')
        ->not->toContain('Enter a service value')
        ->and(DB::table('afina_mappings')->count())->toBe(0)
        ->and((string) $page->getContent())->not->toContain('Mapped now')
        ->and(AfinaValidatingConnector::$calls)->toBe([['product_sku', 'VASE', 'VASE-STONE']]);
});

it('saves a valid value from the manager as the connector normalized it, then shows it mapped', function () {
    $saved = afinaManagerPost('mappingSave', ['connection' => $this->connection->id(), 'domain' => 'product_sku', 'key' => 'VASE', 'value' => '8', 'reason' => 'owner']);
    $page = (string) afinaManagerGet(['tab' => 'mappings', 'connection' => $this->connection->id()])->getContent();

    expect($saved->getStatusCode())->toBe(303)
        ->and(json_decode((string) DB::table('afina_mappings')->value('target_value'), true))->toBe(8)
        ->and($page)->toContain('Mapped now');
});

it('refuses an invalid value in afina.mapping.save with the reason and the suggested value', function () {
    $refused = afinaValidationSave($this->connection->id(), 'VASE-STONE');
    $other = afinaValidationSave($this->connection->id(), 'nope');
    $missing = afinaMcpOps()->mappings(['connection' => $this->connection->id()])['missing'];

    expect($refused['ok'])->toBeFalse()
        ->and($refused['data'])->toMatchArray(['error' => 'afina.mapping_invalid', 'status' => 422, 'suggested_value' => 8,
            'message' => 'Enter the numeric Dolibarr product id; product 8 has the ref VASE-STONE.'])
        // No translation: the connector's English text with its placeholders filled.
        ->and($other['data']['message'])->toBe('A product_sku value is the numeric Dolibarr product id; nope is not one.')
        ->and($other['data'])->not->toHaveKey('suggested_value')
        ->and(DB::table('afina_mappings')->count())->toBe(0)
        ->and($missing[0]['mapped_now'])->toBeFalse();
});

it('saves a valid value through afina.mapping.save and says it was normalized', function () {
    $saved = afinaValidationSave($this->connection->id(), '8');
    $json = afinaValidationSave($this->connection->id(), '9', ['json' => true, 'expected_revision' => 1]);

    expect($saved['data']['mapping'])->toBe(['domain' => 'product_sku', 'key' => 'VASE', 'source' => '', 'revision' => 1, 'normalized' => true])
        ->and($json['data']['mapping'])->toBe(['domain' => 'product_sku', 'key' => 'VASE', 'source' => '', 'revision' => 2])
        ->and(AfinaValidatingConnector::$calls[1])->toBe(['product_sku', 'VASE', 9])
        ->and(afinaMcpOps()->mappings(['connection' => $this->connection->id()])['missing'][0]['mapped_now'])->toBeTrue();
});

it('saves nothing when the connector cannot check the value, without leaking the failure', function () {
    $failed = afinaValidationSave($this->connection->id(), 'down');
    $page = afinaManagerPost('mappingSave', ['connection' => $this->connection->id(), 'domain' => 'product_sku', 'key' => 'VASE', 'value' => 'down', 'reason' => 'owner']);

    expect($failed['data'])->toMatchArray(['error' => 'afina.mapping_unchecked', 'status' => 503, 'reason' => 'unavailable'])
        ->and($failed['data']['message'])->toContain('could not check this value')
        ->and($failed['json'])->not->toContain('secret')->not->toContain('timeout')
        ->and($page->getStatusCode())->toBe(503)
        ->and((string) $page->getContent())->toContain('could not check this value')
        ->and(DB::table('afina_mappings')->count())->toBe(0);
});

it('tells a rights failure of the check apart from an outage, by the validator\'s reason only', function () {
    $denied = afinaValidationSave($this->connection->id(), 'forbidden');
    $page = afinaManagerPost('mappingSave', ['connection' => $this->connection->id(), 'domain' => 'product_sku', 'key' => 'VASE', 'value' => 'forbidden', 'reason' => 'owner']);
    $odd = afinaValidationSave($this->connection->id(), 'odd');

    expect($denied['data'])->toMatchArray(['error' => 'afina.mapping_unchecked', 'status' => 502, 'reason' => 'permission_denied'])
        ->and($denied['data']['message'])->toContain('lacks a right')->not->toContain('Try again when')
        ->and($denied['json'])->not->toContain('secret')->not->toContain('403')
        ->and((string) $page->getContent())->toContain('lacks a right')->not->toContain('secret')
        ->and($odd['data'])->toMatchArray(['reason' => 'failed', 'message' => 'The connected service could not check this value, so it was not saved.'])
        ->and(DB::table('afina_mappings')->count())->toBe(0);
});

it('checks only before saving: other domains pass and a revision conflict is refused first', function () {
    $tax = afinaValidationSave($this->connection->id(), 'anything', ['domain' => 'tax', 'key' => 'vat20']);
    afinaValidationSave($this->connection->id(), '8');
    $blind = afinaValidationSave($this->connection->id(), 'VASE-STONE');

    expect($tax['ok'])->toBeTrue()
        ->and($blind['data']['error'])->toBe('afina.conflict')
        ->and(array_column(AfinaValidatingConnector::$calls, 2))->toBe(['anything', '8']);
});

it('stores any value as typed for a connector without the check and for an unregistered one', function (string $provider) {
    $connection = afinaMcpConnection($provider);
    $saved = afinaValidationSave($connection->id(), 'VASE-STONE');
    $manager = afinaManagerPost('mappingSave', ['connection' => $connection->id(), 'domain' => 'product_sku', 'key' => 'OTHER', 'value' => 'free text', 'reason' => 'owner']);

    expect($saved['data']['mapping'])->toBe(['domain' => 'product_sku', 'key' => 'VASE', 'source' => '', 'revision' => 1])
        ->and($manager->getStatusCode())->toBe(303)
        ->and(DB::table('afina_mappings')->where('connection_id', $connection->id())->pluck('target_value')->all())->toEqualCanonicalizing(['"VASE-STONE"', '"free text"'])
        ->and(AfinaValidatingConnector::$calls)->toBe([]);
})->with(['plainerp', 'stripe']);
