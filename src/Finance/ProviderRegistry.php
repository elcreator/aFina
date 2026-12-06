<?php

namespace Elcreator\aFina\Finance;

use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Contracts\WebhookPaymentProvider;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Illuminate\Container\Container;

/**
 * Payment providers registered in code, by manifest id. Registration validates
 * and stores only: it makes no network call, instantiates nothing and enables
 * no connection. A connection whose provider is not registered stays unavailable.
 */
final class ProviderRegistry
{
    /** Capabilities that need an extra contract beyond PaymentProviderInterface. */
    private const CAPABILITY_CONTRACTS = [
        ProviderManifest::CAPABILITY_WEBHOOKS => WebhookPaymentProvider::class,
    ];

    /** @var array<string, array{manifest: ProviderManifest, class: class-string<PaymentProviderInterface>}> */
    private array $providers = [];

    /** @var array<string, PaymentProviderInterface> */
    private array $instances = [];

    /** @param class-string<PaymentProviderInterface> $providerClass */
    public function registerProvider(ProviderManifest $manifest, string $providerClass): void
    {
        $id = $manifest->id;

        if (isset($this->providers[$id])) {
            throw new ProviderException("Payment provider {$id} is already registered by {$this->providers[$id]['class']}.");
        }

        if ($manifest->sdkMajor() !== ProviderManifest::SDK_MAJOR) {
            throw new ProviderException("Payment provider {$id} targets SDK {$manifest->sdkVersion}; this Finance implements SDK "
                . ProviderManifest::SDK_MAJOR . '. Install a matching provider package version.');
        }

        if (!class_exists($providerClass) || !is_subclass_of($providerClass, PaymentProviderInterface::class)) {
            throw new ProviderException("Payment provider {$id}: {$providerClass} must implement " . PaymentProviderInterface::class . '.');
        }

        if (!$manifest->has(ProviderManifest::CAPABILITY_CREATE)) {
            throw new ProviderException("Payment provider {$id} must declare the create capability.");
        }

        foreach (self::CAPABILITY_CONTRACTS as $capability => $contract) {
            if ($manifest->has($capability) && !is_subclass_of($providerClass, $contract)) {
                throw new ProviderException("Payment provider {$id} declares {$capability} but {$providerClass} does not implement {$contract}.");
            }
        }

        $this->providers[$id] = ['manifest' => $manifest, 'class' => $providerClass];
    }

    public function has(string $id): bool
    {
        return isset($this->providers[$id]);
    }

    public function manifest(string $id): ProviderManifest
    {
        return ($this->providers[$id] ?? throw new ProviderException("Payment provider {$id} is not available."))['manifest'];
    }

    /** Resolved lazily through the container, once per registry. */
    public function provider(string $id): PaymentProviderInterface
    {
        if (isset($this->instances[$id])) {
            return $this->instances[$id];
        }

        $entry = $this->providers[$id] ?? throw new ProviderException("Payment provider {$id} is not available.");
        $provider = Container::getInstance()->make($entry['class']);

        if ($provider->manifest()->id !== $id) {
            throw new ProviderException("Payment provider {$id}: {$entry['class']} reports a different manifest id.");
        }

        return $this->instances[$id] = $provider;
    }

    /** The provider, if it is registered and takes webhooks. */
    public function webhookProvider(string $id): ?WebhookPaymentProvider
    {
        if (!$this->has($id) || !$this->manifest($id)->has(ProviderManifest::CAPABILITY_WEBHOOKS)) {
            return null;
        }

        $provider = $this->provider($id);

        return $provider instanceof WebhookPaymentProvider ? $provider : null;
    }

    /** @return list<ProviderManifest> */
    public function all(): array
    {
        return array_values(array_map(static fn (array $entry) => $entry['manifest'], $this->providers));
    }
}
