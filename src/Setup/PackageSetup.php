<?php

namespace Elcreator\aFina\Setup;

/**
 * What a package knows about the setup of one of its connections. Null means that it does not say, which aFina shows
 * as unknown; an empty list means that there is none.
 */
final readonly class PackageSetup
{
    /**
     * @param ?list<MappingNeed> $mappings the mappings this connection needs as it is set up now
     * @param ?list<SyncNeed> $syncs the regular runs that read from or write to the service outside aFina's deliveries
     * @param ?list<OpenQuestion> $questions decisions nobody has taken yet
     * @param ?bool $oneRoute only asked with several connections of the provider in one environment: true when an
     *        order reaches exactly one of them, false when it may reach more
     * @param ?string $booksZone the time zone (IANA) in which the package takes the days of this connection for the books,
     *        such as the dates of its invoices. aFina compares it with the time zone of the business and changes neither
     */
    public function __construct(
        public ?array $mappings = null,
        public ?array $syncs = null,
        public ?array $questions = null,
        public ?bool $oneRoute = null,
        public ?string $booksZone = null,
    ) {
        foreach ([[$mappings, MappingNeed::class], [$syncs, SyncNeed::class], [$questions, OpenQuestion::class]] as [$list, $class]) {
            foreach ($list ?? [] as $entry) {
                $entry instanceof $class || throw new SetupException("A package describes its setup with {$class}.");
            }
        }
    }
}
