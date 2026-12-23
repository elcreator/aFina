<?php

namespace Elcreator\aFina\Settlement;

/** A period of an account as it is known now, calculated anew at every reading. */
final readonly class SettlementStatement
{
    /**
     * @param bool $complete whether one reading got the whole period after it ended
     * @param string|null $asOf the provider's time of the newest complete reading
     * @param string|null $problem why the newest reading is partial, one of SettlementImporter's; null when it is complete
     * @param list<SettlementLine> $lines
     * @param array<string, array<string, string>> $findings about the period as a whole
     * @param string|null $reason what the source said of the page that cut the newest reading short, one of SettlementPage::REASONS
     * @param string|null $note the source's text to that reason, secrets masked
     */
    public function __construct(
        public string $id,
        public SettlementScope $scope,
        public string $from,
        public string $to,
        public bool $complete,
        public ?string $asOf,
        public ?string $problem,
        public array $lines,
        public array $findings,
        public ?string $reason = null,
        public ?string $note = null,
    ) {
    }

    public function line(string $currency, string $balance = SettlementEntry::MAIN): ?SettlementLine
    {
        foreach ($this->lines as $line) {
            if ($line->currency === $currency && $line->balance === $balance) {
                return $line;
            }
        }

        return null;
    }
}
