<?php

namespace Elcreator\aFina\Commerce;

use Psr\Log\LoggerInterface;

/**
 * Packages that know why a line is delivered electronically declare it here at boot, whatever order they boot in:
 * a gift card package names its cards, a subscription package its plans. A declared line counts as electronic even
 * when the shop has no "virtual" mark on the product. Lines that are shipped are never asked about.
 */
final class ElectronicReasons
{
    /** @var array<string, \Closure(OrderLine): ?string> */
    private array $resolvers = [];

    /** @var array<string, true> */
    private array $failed = [];

    public function __construct(private ?LoggerInterface $logger = null)
    {
    }

    /**
     * @param string $package the declaring package; a second call with the same name replaces the first
     * @param \Closure(OrderLine): ?string $reason one of ElectronicReason::ALL for a line of the package, else null
     */
    public function declare(string $package, \Closure $reason): void
    {
        $this->resolvers[$package] = $reason;
    }

    /** The first known reason, in the order of declaration. A resolver that throws is skipped. */
    public function of(OrderLine $line): ?string
    {
        foreach ($this->resolvers as $package => $resolver) {
            try {
                $reason = ElectronicReason::of($resolver($line));
            } catch (\Throwable $e) {
                if (!isset($this->failed[$package])) {
                    $this->failed[$package] = true;
                    $this->logger?->warning('aFina skipped a package that failed to tell why a line is electronic.', ['package' => $package, 'exception' => $e::class]);
                }

                continue;
            }

            if ($reason !== null) {
                return $reason;
            }
        }

        return null;
    }
}
